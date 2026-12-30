<?php
/**
 * Страница «Налаштування → Telegram».
 *
 * @package Telegram_SA
 */

defined( 'ABSPATH' ) || exit;

final class Telegram_SA_Settings {

	const PAGE         = 'telegram-sa';
	const NOTICE_KEY   = 'telegram_sa_notice_';
	const STATUS_KEY   = 'tgsa_webhook_status';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_telegram_sa_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_telegram_sa_chats', array( __CLASS__, 'handle_chats' ) );
		add_action( 'admin_post_telegram_sa_webhook', array( __CLASS__, 'handle_webhook' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Палитра цветов и живой предпросмотр окна чата на странице настроек.
	 */
	public static function assets( $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		// Вкладки: без JS видны все блоки; с JS — один активный, выбор запоминается.
		wp_add_inline_script(
			'wp-color-picker',
			<<<JS
( function () {
	var wrap = document.getElementById( 'tgsa-wrap' );
	if ( ! wrap ) {
		return;
	}
	var links = wrap.querySelectorAll( '.tgsa-tabs a' );
	var panels = wrap.querySelectorAll( '.tgsa-tab' );
	var KEY = 'tgsaSettingsTab';
	var show = function ( id ) {
		if ( ! document.getElementById( id ) ) {
			id = panels[ 0 ].id;
		}
		panels.forEach( function ( p ) {
			p.classList.toggle( 'is-active', p.id === id );
		} );
		links.forEach( function ( a ) {
			var on = a.getAttribute( 'href' ) === '#' + id;
			a.classList.toggle( 'nav-tab-active', on );
			a.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		try {
			window.localStorage.setItem( KEY, id );
		} catch ( e ) {}
	};
	wrap.classList.add( 'tgsa-js' );
	links.forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			var id = a.getAttribute( 'href' ).slice( 1 );
			show( id );
			if ( window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + id );
			}
		} );
	} );
	var start = window.location.hash.slice( 1 );
	if ( ! start ) {
		try {
			start = window.localStorage.getItem( KEY ) || '';
		} catch ( e ) {}
	}
	show( start );
} )();
JS
		);

		$defaults = wp_json_encode( Telegram_SA_Chat::COLOR_DEFAULTS );
		wp_add_inline_script(
			'wp-color-picker',
			<<<JS
jQuery( function ( $ ) {
	var defaults = {$defaults};
	var preview = document.getElementById( 'tgsa-color-preview' );
	var rgb = function ( hex ) {
		hex = String( hex ).replace( '#', '' );
		if ( 3 === hex.length ) {
			hex = hex.replace( /./g, '\$&\$&' );
		}
		return [ parseInt( hex.slice( 0, 2 ), 16 ), parseInt( hex.slice( 2, 4 ), 16 ), parseInt( hex.slice( 4, 6 ), 16 ) ];
	};
	var rgba = function ( v, a ) {
		return 'rgba(' + v.join( ',' ) + ',' + a + ')';
	};
	var apply = function () {
		if ( ! preview ) {
			return;
		}
		var c = {};
		$( '.tgsa-color' ).each( function () {
			var key = $( this ).data( 'key' );
			var val = $( this ).val();
			c[ key ] = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test( val ) ? val : defaults[ key ];
		} );
		var bg = rgb( c.bg ), text = rgb( c.text ), accent = rgb( c.accent );
		var raised = bg.map( function ( n, i ) {
			return Math.round( n * 0.92 + text[ i ] * 0.08 );
		} );
		var vars = {
			'--jc-bg': c.bg, '--jc-text': c.text, '--jc-gold': c.accent,
			'--jc-muted': rgba( text, '.6' ), '--jc-line': rgba( accent, '.45' ),
			'--jc-soft': rgba( accent, '.14' ), '--jc-bubble': rgba( text, '.06' ),
			'--jc-raised': 'rgb(' + raised.join( ',' ) + ')'
		};
		Object.keys( vars ).forEach( function ( k ) {
			preview.style.setProperty( k, vars[ k ] );
		} );
	};
	$( '.tgsa-color' ).wpColorPicker( { change: function () { setTimeout( apply, 0 ); }, clear: function () { setTimeout( apply, 0 ); } } );
	$( '.tgsa-preset' ).on( 'click', function () {
		var d = $( this ).data();
		[ 'bg', 'text', 'accent' ].forEach( function ( k ) {
			$( '#tgsa-color-' + k ).wpColorPicker( 'color', String( d[ k ] ) );
		} );
	} );
	apply();
} );
JS
		);
	}

	public static function menu(): void {
		add_options_page( __( 'Telegram notifications', 'telegram-sa' ), 'Telegram', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function register(): void {
		register_setting(
			self::PAGE,
			TELEGRAM_SA_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		$ids = preg_split( '/[\s,;]+/', (string) ( $input['chat_ids'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		$bad = array_diff( $ids, array_filter( $ids, array( 'Telegram_SA_Api', 'is_chat_id' ) ) );
		if ( $bad ) {
			/* translators: %s: list of rejected chat IDs */
			add_settings_error( TELEGRAM_SA_OPTION, 'chat_ids', sprintf( __( 'Skipped invalid chat_id values: %s', 'telegram-sa' ), implode( ', ', $bad ) ) );
		}

		// Адреса для пересылки писем: почта или маска домена (*@example.com).
		$mail_all = array_map( 'strtolower', preg_split( '/[\s,;]+/', sanitize_textarea_field( wp_unslash( $input['mail_to'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		$mail_ok  = array_values( array_unique( array_filter( $mail_all, array( 'Telegram_SA_Mail', 'is_pattern' ) ) ) );
		$mail_bad = array_diff( $mail_all, $mail_ok );
		if ( $mail_bad ) {
			/* translators: %s: list of rejected email addresses */
			add_settings_error( TELEGRAM_SA_OPTION, 'mail_to', sprintf( __( 'Skipped invalid email addresses: %s', 'telegram-sa' ), implode( ', ', $mail_bad ) ) );
		}

		$saved = array(
			'token'       => sanitize_text_field( wp_unslash( $input['token'] ?? '' ) ),
			'chat_ids'    => implode( "\n", array_diff( $ids, $bad ) ),
			'cf7_enabled' => empty( $input['cf7_enabled'] ) ? 0 : 1,
			'cf7_forms'   => array_values( array_filter( array_map( 'absint', (array) ( $input['cf7_forms'] ?? array() ) ) ) ),
			'woo_enabled'   => empty( $input['woo_enabled'] ) ? 0 : 1,
			'mail_mode'     => in_array( $input['mail_mode'] ?? '', array( 'match', 'any' ), true ) ? $input['mail_mode'] : 'off',
			'mail_to'       => implode( "\n", $mail_ok ),
			'chat_enabled'  => empty( $input['chat_enabled'] ) ? 0 : 1,
			'chat_title'    => sanitize_text_field( wp_unslash( $input['chat_title'] ?? '' ) ),
			'chat_subtitle' => sanitize_text_field( wp_unslash( $input['chat_subtitle'] ?? '' ) ),
			'chat_welcome'  => sanitize_textarea_field( wp_unslash( $input['chat_welcome'] ?? '' ) ),
			'chat_link'     => esc_url_raw( trim( wp_unslash( $input['chat_link'] ?? '' ) ), array( 'http', 'https', 'tg' ) ),
			'chat_emoji'    => empty( $input['chat_emoji'] ) ? 0 : 1,
			'chat_voice'    => empty( $input['chat_voice'] ) ? 0 : 1,
			'chat_button'   => in_array( $input['chat_button'] ?? '', array( 'icon', 'none' ), true ) ? $input['chat_button'] : 'text',
			'chat_trigger'  => self::selectors( (string) wp_unslash( $input['chat_trigger'] ?? '' ) ),
			'chat_label'    => sanitize_text_field( wp_unslash( $input['chat_label'] ?? '' ) ),
			'chat_color_bg'     => (string) sanitize_hex_color( trim( wp_unslash( $input['chat_color_bg'] ?? '' ) ) ),
			'chat_color_text'   => (string) sanitize_hex_color( trim( wp_unslash( $input['chat_color_text'] ?? '' ) ) ),
			'chat_color_accent' => (string) sanitize_hex_color( trim( wp_unslash( $input['chat_color_accent'] ?? '' ) ) ),
		);

		// Текст, совпадающий со стандартным, не сохраняем: стандартный всегда выводится на языке посетителя.
		$defaults = telegram_sa_defaults();
		foreach ( Telegram_SA_I18n::WPML_KEYS as $key ) {
			if ( $saved[ $key ] === $defaults[ $key ] ) {
				unset( $saved[ $key ] );
			}
		}
		Telegram_SA_I18n::register_strings( $saved );

		return $saved;
	}

	/**
	 * Список селекторов через запятую. Слово без точки и решётки считаем классом.
	 */
	private static function selectors( string $value ): string {
		$list = array();
		foreach ( preg_split( '/[,\r\n]+/', sanitize_textarea_field( $value ) ) as $item ) {
			$item = trim( $item );
			if ( '' !== $item ) {
				$list[] = preg_match( '/^[A-Za-z_][\w-]*$/', $item ) ? '.' . $item : $item;
			}
		}

		return implode( ', ', $list );
	}

	/**
	 * Подсказка под полем, которое переводится: показывается, только если установлен плагин мультиязычности.
	 */
	private static function ml_hint(): void {
		switch ( Telegram_SA_I18n::multilingual() ) {
			case 'wpml':
				$text = __( 'Enter the text in the site default language, then translate it for the other languages in WPML → String Translation (domain “Telegram Chat SA”).', 'telegram-sa' );
				break;
			case 'polylang':
				$text = __( 'Enter the text in the site default language, then translate it for the other languages in Languages → Translations (group “Telegram Chat SA”).', 'telegram-sa' );
				break;
			case 'other':
				$text = __( 'A multilingual plugin is active: translate this text for the other languages with it.', 'telegram-sa' );
				break;
			default:
				return;
		}
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Разрешённая разметка в пояснениях на странице настроек.
	 */
	private static function html(): array {
		return array(
			'a'    => array( 'href' => true, 'target' => true, 'rel' => true ),
			'code' => array(),
		);
	}

	/**
	 * Повторно подключить (или снять) вебхук чата.
	 */
	public static function handle_webhook(): void {
		self::guard( 'telegram_sa_webhook' );

		$result = Telegram_SA_Chat::sync_webhook();
		delete_transient( self::STATUS_KEY );
		self::redirect(
			is_wp_error( $result )
				? array( 'type' => 'error', 'text' => sprintf( /* translators: %s: error message */ __( 'Webhook: %s', 'telegram-sa' ), $result->get_error_message() ) )
				: array( 'type' => 'success', 'text' => ! Telegram_SA_Chat::switched_on( telegram_sa_options() ) ? __( 'Webhook disabled.', 'telegram-sa' ) : __( 'Webhook connected.', 'telegram-sa' ) ),
			'chat'
		);
	}

	/**
	 * Состояние вебхука для страницы настроек.
	 */
	private static function webhook_status(): array {
		// Ответ Telegram кэшируется на минуту: открытие настроек не должно ждать сеть каждый раз.
		$cached = get_transient( self::STATUS_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$status = self::build_webhook_status();
		set_transient( self::STATUS_KEY, $status, 'error' === $status['type'] ? 15 : MINUTE_IN_SECONDS );

		return $status;
	}

	private static function build_webhook_status(): array {
		$info = Telegram_SA_Api::request( 'getWebhookInfo', array(), 4 );
		if ( is_wp_error( $info ) ) {
			return array( 'type' => 'error', 'text' => $info->get_error_message() );
		}

		$url = (string) ( $info['url'] ?? '' );
		if ( '' === $url ) {
			return array( 'type' => 'warning', 'text' => __( 'Not connected — manager replies will not reach the site. Click “Connect webhook”.', 'telegram-sa' ) );
		}
		if ( Telegram_SA_Chat::webhook_url() !== $url ) {
			return array( 'type' => 'warning', 'text' => sprintf( /* translators: %s: webhook URL */ __( 'The bot sends updates to a different address (%s). Click “Connect webhook”.', 'telegram-sa' ), $url ) );
		}
		if ( ! empty( $info['last_error_message'] ) && ! empty( $info['last_error_date'] ) && time() - (int) $info['last_error_date'] < DAY_IN_SECONDS ) {
			return array( 'type' => 'error', 'text' => sprintf( /* translators: 1: error message, 2: date and time */ __( 'Connected, but Telegram cannot reach the site: %1$s (%2$s)', 'telegram-sa' ), $info['last_error_message'], wp_date( 'd.m.Y H:i', (int) $info['last_error_date'] ) ) );
		}

		return array( 'type' => 'success', 'text' => sprintf( /* translators: %d: number of pending updates */ __( 'Connected. Pending updates: %d.', 'telegram-sa' ), (int) ( $info['pending_update_count'] ?? 0 ) ) );
	}

	/**
	 * Тестовое сообщение во все чаты.
	 */
	public static function handle_test(): void {
		self::guard( 'telegram_sa_test' );

		$text = Telegram_SA_I18n::manager(
			static function (): string {
				return '✅ <b>' . Telegram_SA_Api::esc( __( 'Test message', 'telegram-sa' ) ) . '</b>' . "\n" . wp_date( 'd.m.Y H:i' );
			}
		);
		$ok   = Telegram_SA_Api::send( $text );

		self::redirect(
			$ok
				? array( 'type' => 'success', 'text' => __( 'Message sent.', 'telegram-sa' ) )
				: array( 'type' => 'error', 'text' => trim( __( 'Failed to send.', 'telegram-sa' ) . ' ' . self::last_error_text() ) )
		);
	}

	/**
	 * Чаты, в которых боту недавно писали (getUpdates), чтобы узнать chat_id.
	 */
	public static function handle_chats(): void {
		self::guard( 'telegram_sa_chats' );

		$updates = Telegram_SA_Api::request( 'getUpdates', array( 'limit' => 100 ) );
		if ( is_wp_error( $updates ) ) {
			// Пока активен вебхук чата, getUpdates недоступен — показываем чаты, которые видел вебхук.
			$seen = Telegram_SA_Chat::seen_chats();
			self::redirect(
				$seen
					? array( 'type' => 'success', 'text' => __( 'Chats the bot has received messages from:', 'telegram-sa' ), 'chats' => $seen )
					: array( 'type' => 'warning', 'text' => __( 'Chat is enabled, so the bot receives messages through the webhook. Send the bot any message (or write in a group with the bot) and click the button again.', 'telegram-sa' ) )
			);
		}

		$chats = array();
		foreach ( $updates as $update ) {
			foreach ( array( 'message', 'channel_post', 'my_chat_member', 'edited_message' ) as $key ) {
				if ( empty( $update[ $key ]['chat']['id'] ) ) {
					continue;
				}
				$chat  = $update[ $key ]['chat'];
				$title = $chat['title'] ?? trim( ( $chat['first_name'] ?? '' ) . ' ' . ( $chat['last_name'] ?? '' ) );
				if ( ! empty( $chat['username'] ) ) {
					$title .= ' (@' . $chat['username'] . ')';
				}
				$chats[ (string) $chat['id'] ] = array(
					'id'    => (string) $chat['id'],
					'title' => $title,
					'type'  => $chat['type'] ?? '',
				);
				// Сообщение из ветки группы с темами: показываем и ID для этой ветки.
				if ( ! empty( $update[ $key ]['is_topic_message'] ) && ! empty( $update[ $key ]['message_thread_id'] ) ) {
					$topic_id           = $chat['id'] . ':' . (int) $update[ $key ]['message_thread_id'];
					$chats[ $topic_id ] = array(
						'id'    => (string) $topic_id,
						'title' => $title . ' — ' . __( 'topic', 'telegram-sa' ),
						'type'  => $chat['type'] ?? '',
					);
				}
			}
		}

		self::redirect(
			$chats
				? array( 'type' => 'success', 'text' => __( 'Chats found:', 'telegram-sa' ), 'chats' => array_values( $chats ) )
				: array( 'type' => 'warning', 'text' => __( 'No chats found. Send the bot any message (or add it to a group and write there), then click the button again.', 'telegram-sa' ) )
		);
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'telegram-sa' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function redirect( array $notice, string $tab = 'connection' ): void {
		set_transient( self::NOTICE_KEY . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) . '#tgsa-tab-' . $tab );
		exit;
	}

	private static function last_error_text(): string {
		$error = get_option( Telegram_SA_Api::ERROR_OPTION );

		return is_array( $error ) && ! empty( $error['message'] ) ? (string) $error['message'] : '';
	}

	private static function cf7_forms(): array {
		if ( ! post_type_exists( 'wpcf7_contact_form' ) ) {
			return array();
		}

		return get_posts(
			array(
				'post_type'      => 'wpcf7_contact_form',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$o      = telegram_sa_options();
		$name   = TELEGRAM_SA_OPTION;
		$forms  = self::cf7_forms();
		$error  = get_option( Telegram_SA_Api::ERROR_OPTION );
		$chat_status = Telegram_SA_Chat::switched_on( $o ) && '' !== trim( $o['token'] ) ? self::webhook_status() : array();
		$notice = get_transient( self::NOTICE_KEY . get_current_user_id() );
		delete_transient( self::NOTICE_KEY . get_current_user_id() );
		?>
		<div class="wrap" id="tgsa-wrap">
			<h1><?php esc_html_e( 'Telegram notifications', 'telegram-sa' ); ?></h1>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible">
					<p><?php echo esc_html( $notice['text'] ); ?></p>
					<?php if ( ! empty( $notice['chats'] ) ) : ?>
						<table class="widefat striped" style="max-width:640px;margin:0 0 12px">
							<thead><tr><th>chat_id</th><th><?php esc_html_e( 'Title', 'telegram-sa' ); ?></th><th><?php esc_html_e( 'Type', 'telegram-sa' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $notice['chats'] as $chat ) : ?>
								<tr>
									<td><code><?php echo esc_html( $chat['id'] ); ?></code></td>
									<td><?php echo esc_html( $chat['title'] ); ?></td>
									<td><?php echo esc_html( $chat['type'] ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<style>
				.tgsa-js .tgsa-tab { display: none; }
				.tgsa-js .tgsa-tab.is-active { display: block; }
				.tgsa-tabs { margin-bottom: 4px; }
			</style>
			<h2 class="nav-tab-wrapper tgsa-tabs" role="tablist">
				<a href="#tgsa-tab-connection" class="nav-tab" role="tab"><?php esc_html_e( 'Connection', 'telegram-sa' ); ?></a>
				<a href="#tgsa-tab-chat" class="nav-tab" role="tab"><?php esc_html_e( 'Online chat', 'telegram-sa' ); ?></a>
				<a href="#tgsa-tab-design" class="nav-tab" role="tab"><?php esc_html_e( 'Appearance', 'telegram-sa' ); ?></a>
				<a href="#tgsa-tab-integrations" class="nav-tab" role="tab"><?php esc_html_e( 'Integrations', 'telegram-sa' ); ?></a>
			</h2>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>

				<div class="tgsa-tab" id="tgsa-tab-connection">
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="tgsa-tg-token"><?php esc_html_e( 'Bot token', 'telegram-sa' ); ?></label></th>
						<td>
							<input type="password" id="tgsa-tg-token" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[token]" value="<?php echo esc_attr( $o['token'] ); ?>" autocomplete="off" spellcheck="false">
							<p class="description"><?php echo wp_kses( __( 'Create a bot in <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> with the <code>/newbot</code> command and paste the token you receive.', 'telegram-sa' ), self::html() ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chats">Chat ID</label></th>
						<td>
							<textarea id="tgsa-tg-chats" class="regular-text code" rows="3" name="<?php echo esc_attr( $name ); ?>[chat_ids]"><?php echo esc_textarea( $o['chat_ids'] ); ?></textarea>
							<p class="description"><?php echo wp_kses( __( 'One or more, each on a new line. A personal chat, a group (<code>-100…</code>) or a channel (<code>@name</code>, the bot must be an administrator). For a topic of a group with topics add the topic number: <code>-100…:12</code>. To find the ID, write to the bot and click “Find chat_id” below.', 'telegram-sa' ), self::html() ); ?></p>
						</td>
					</tr>
					</table>
				<h2 style="margin-top:24px"><?php esc_html_e( 'Testing', 'telegram-sa' ); ?></h2>
				<p><?php esc_html_e( 'Save the settings first.', 'telegram-sa' ); ?></p>
				<p style="display:flex;gap:8px;flex-wrap:wrap">
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=telegram_sa_chats' ), 'telegram_sa_chats' ) ); ?>"><?php esc_html_e( 'Find chat_id', 'telegram-sa' ); ?></a>
					<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=telegram_sa_test' ), 'telegram_sa_test' ) ); ?>"><?php esc_html_e( 'Send test message', 'telegram-sa' ); ?></a>
				</p>

				<?php if ( is_array( $error ) && ! empty( $error['message'] ) ) : ?>
					<p class="description">
						<?php /* translators: %s: date and time */ echo esc_html( sprintf( __( 'Last error (%s):', 'telegram-sa' ), wp_date( 'd.m.Y H:i', (int) $error['time'] ) ) ); ?>
						<code><?php echo esc_html( $error['message'] ); ?></code>
					</p>
				<?php endif; ?>
				</div>

				<div class="tgsa-tab" id="tgsa-tab-chat">
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Online chat', 'telegram-sa' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[chat_enabled]" value="1" <?php checked( $o['chat_enabled'] ); ?>> <?php esc_html_e( 'Show the chat button on the site', 'telegram-sa' ); ?></label>
							<?php if ( $chat_status ) : ?>
								<p class="description" style="margin-top:8px">
									<strong><?php esc_html_e( 'Webhook:', 'telegram-sa' ); ?></strong>
									<span style="color:<?php echo esc_attr( 'success' === $chat_status['type'] ? '#00a32a' : ( 'error' === $chat_status['type'] ? '#d63638' : '#996800' ) ); ?>"><?php echo esc_html( $chat_status['text'] ); ?></span>
								</p>
							<?php endif; ?>
							<?php $last_hook = Telegram_SA_Chat::switched_on( $o ) ? Telegram_SA_Chat::last_hook() : array(); ?>
							<p class="description" style="margin-top:4px">
								<strong><?php esc_html_e( 'Last message from Telegram:', 'telegram-sa' ); ?></strong>
								<?php if ( $last_hook ) : ?>
									<span style="color:<?php echo esc_attr( 'success' === $last_hook['type'] ? '#00a32a' : ( 'error' === $last_hook['type'] ? '#d63638' : '#996800' ) ); ?>"><?php echo esc_html( $last_hook['text'] ); ?></span>
								<?php else : ?>
									<?php esc_html_e( 'nothing received yet.', 'telegram-sa' ); ?>
								<?php endif; ?>
							</p>
							<?php if ( Telegram_SA_Chat::switched_on( $o ) ) : ?>
								<p style="margin:8px 0 4px">
									<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=telegram_sa_webhook' ), 'telegram_sa_webhook' ) ); ?>"><?php esc_html_e( 'Connect webhook', 'telegram-sa' ); ?></a>
								</p>
								<p class="description"><?php esc_html_e( 'Save the settings first, then connect the webhook. Repeat it if you change the token or the site address. Without the webhook, manager replies will not reach the chat on the site.', 'telegram-sa' ); ?></p>
							<?php endif; ?>
							<div style="max-width:640px;margin-top:12px;padding:10px 14px;background:#f6f7f7;border-left:4px solid #2271b1">
								<strong><?php esc_html_e( 'How the online chat works', 'telegram-sa' ); ?></strong>
								<ol style="margin:8px 0 0 18px">
									<li><?php esc_html_e( 'Enter the bot token and Chat ID, tick “Show the chat button on the site” and save the settings.', 'telegram-sa' ); ?></li>
									<li><?php esc_html_e( 'Click “Connect webhook”. The status above must read “Connected”.', 'telegram-sa' ); ?></li>
									<li><?php esc_html_e( 'A visitor writes in the chat — the bot sends you a message “New chat from the site” in Telegram.', 'telegram-sa' ); ?></li>
									<li><?php esc_html_e( 'To answer, press “Reply” on exactly that message (right-click or long-press) and type your answer. A plain message to the bot is not linked to the visitor.', 'telegram-sa' ); ?></li>
									<li><?php esc_html_e( 'The bot puts a 👍 under your answer — it has been delivered to the chat on the site.', 'telegram-sa' ); ?></li>
								</ol>
								<p class="description" style="margin-top:8px"><?php esc_html_e( 'Replies are accepted only from the chats listed in Chat ID. The webhook works only on a public site with HTTPS, not on a local one.', 'telegram-sa' ); ?></p>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Emoji', 'telegram-sa' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[chat_emoji]" value="1" <?php checked( $o['chat_emoji'] ); ?>> <?php esc_html_e( 'Show the emoji button in the message field', 'telegram-sa' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Voice input', 'telegram-sa' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[chat_voice]" value="1" <?php checked( $o['chat_voice'] ); ?>> <?php esc_html_e( 'Let visitors dictate messages with a microphone', 'telegram-sa' ); ?></label>
							<p class="description"><?php esc_html_e( 'Speech is turned into text in the message field, and the visitor can correct it before sending. The browser does the recognition (audio may be processed by its vendor, for example Google or Apple). Works over HTTPS in Chrome, Edge and Safari; in browsers without speech recognition the button is not shown.', 'telegram-sa' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chat-title"><?php esc_html_e( 'Chat title', 'telegram-sa' ); ?></label></th>
						<td><input type="text" id="tgsa-tg-chat-title" class="regular-text" name="<?php echo esc_attr( $name ); ?>[chat_title]" value="<?php echo esc_attr( $o['chat_title'] ); ?>"><?php self::ml_hint(); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chat-subtitle"><?php esc_html_e( 'Subtitle', 'telegram-sa' ); ?></label></th>
						<td><input type="text" id="tgsa-tg-chat-subtitle" class="regular-text" name="<?php echo esc_attr( $name ); ?>[chat_subtitle]" value="<?php echo esc_attr( $o['chat_subtitle'] ); ?>"><?php self::ml_hint(); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chat-welcome"><?php esc_html_e( 'Welcome message', 'telegram-sa' ); ?></label></th>
						<td><textarea id="tgsa-tg-chat-welcome" class="large-text" rows="2" name="<?php echo esc_attr( $name ); ?>[chat_welcome]"><?php echo esc_textarea( $o['chat_welcome'] ); ?></textarea><?php self::ml_hint(); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chat-link"><?php esc_html_e( 'Telegram link', 'telegram-sa' ); ?></label></th>
						<td>
							<input type="url" id="tgsa-tg-chat-link" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[chat_link]" value="<?php echo esc_attr( $o['chat_link'] ); ?>" placeholder="https://t.me/...">
							<p class="description"><?php esc_html_e( 'Optional: the “Message us on Telegram” button under the chat. Leave empty to hide it.', 'telegram-sa' ); ?></p>
						</td>
					</tr>
					</table>
				</div>

				<div class="tgsa-tab" id="tgsa-tab-design">
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Chat button', 'telegram-sa' ); ?></th>
						<td>
							<fieldset>
								<label style="display:block;margin-bottom:6px"><input type="radio" name="<?php echo esc_attr( $name ); ?>[chat_button]" value="text" <?php checked( ! in_array( $o['chat_button'], array( 'icon', 'none' ), true ) ); ?>> <?php esc_html_e( 'Icon and text', 'telegram-sa' ); ?></label>
								<label style="display:block;margin-bottom:6px"><input type="radio" name="<?php echo esc_attr( $name ); ?>[chat_button]" value="icon" <?php checked( 'icon' === $o['chat_button'] ); ?>> <?php esc_html_e( 'Icon only', 'telegram-sa' ); ?></label>
									<label style="display:block"><input type="radio" name="<?php echo esc_attr( $name ); ?>[chat_button]" value="none" <?php checked( 'none' === $o['chat_button'] ); ?>> <?php esc_html_e( 'No button: the chat opens only by a click on your element', 'telegram-sa' ); ?></label>
							</fieldset>
							<p style="margin:12px 0 4px"><label for="tgsa-tg-chat-label"><?php esc_html_e( 'Text on the button', 'telegram-sa' ); ?></label></p>
							<input type="text" id="tgsa-tg-chat-label" class="regular-text" name="<?php echo esc_attr( $name ); ?>[chat_label]" value="<?php echo esc_attr( $o['chat_label'] ); ?>" maxlength="30">
							<?php self::ml_hint(); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tgsa-tg-chat-trigger"><?php esc_html_e( 'Open by click on element', 'telegram-sa' ); ?></label></th>
						<td>
							<input type="text" id="tgsa-tg-chat-trigger" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[chat_trigger]" value="<?php echo esc_attr( $o['chat_trigger'] ); ?>" placeholder=".open-chat, #consult">
							<p class="description"><?php echo wp_kses( __( 'Class or ID of your button, link or menu item: <code>.open-chat</code> or <code>#consult</code>, several separated by commas. A click on it opens the chat window with any button settings, even when the chat button is switched off.', 'telegram-sa' ), self::html() ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Chat colors', 'telegram-sa' ); ?></th>
						<td>
							<p style="margin:0 0 6px"><strong><?php esc_html_e( 'Ready-made palettes', 'telegram-sa' ); ?></strong></p>
							<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
								<?php foreach ( Telegram_SA_Chat::presets() as $preset ) : ?>
									<button type="button" class="button tgsa-preset" data-bg="<?php echo esc_attr( $preset[1] ); ?>" data-text="<?php echo esc_attr( $preset[2] ); ?>" data-accent="<?php echo esc_attr( $preset[3] ); ?>" style="display:inline-flex;align-items:center;gap:8px">
										<span aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;gap:3px;width:42px;height:22px;border:1px solid #c3c4c7;border-radius:11px;background:<?php echo esc_attr( $preset[1] ); ?>">
											<i style="width:8px;height:8px;border-radius:50%;background:<?php echo esc_attr( $preset[2] ); ?>"></i>
											<i style="width:8px;height:8px;border-radius:50%;background:<?php echo esc_attr( $preset[3] ); ?>"></i>
										</span>
										<?php echo esc_html( $preset[0] ); ?>
									</button>
								<?php endforeach; ?>
							</div>
							<div style="display:flex;gap:24px;flex-wrap:wrap;align-items:flex-start">
								<?php
								$color_fields = array(
									'bg'     => __( 'Background', 'telegram-sa' ),
									'text'   => __( 'Text', 'telegram-sa' ),
									'accent' => __( 'Accent', 'telegram-sa' ),
								);
								foreach ( $color_fields as $ckey => $clabel ) :
									?>
									<div>
										<label for="tgsa-color-<?php echo esc_attr( $ckey ); ?>" style="display:block;margin-bottom:4px"><?php echo esc_html( $clabel ); ?></label>
										<input type="text" id="tgsa-color-<?php echo esc_attr( $ckey ); ?>" class="tgsa-color" data-key="<?php echo esc_attr( $ckey ); ?>" data-default-color="<?php echo esc_attr( Telegram_SA_Chat::COLOR_DEFAULTS[ $ckey ] ); ?>" name="<?php echo esc_attr( $name ); ?>[chat_color_<?php echo esc_attr( $ckey ); ?>]" value="<?php echo esc_attr( $o[ 'chat_color_' . $ckey ] ); ?>">
									</div>
								<?php endforeach; ?>
								<div id="tgsa-color-preview" style="<?php echo esc_attr( Telegram_SA_Chat::palette_style( $o, true ) ); ?>;width:240px;padding:12px;border:1px solid var(--jc-line);border-radius:14px;background:var(--jc-bg);color:var(--jc-text);font-size:13px">
									<div style="font-weight:600;margin-bottom:8px;color:var(--jc-gold)"><?php esc_html_e( 'Preview', 'telegram-sa' ); ?></div>
									<div style="padding:7px 10px;margin-bottom:6px;max-width:85%;border-radius:12px 12px 12px 4px;background:var(--jc-bubble)"><?php esc_html_e( 'Hello! How can we help?', 'telegram-sa' ); ?></div>
									<div style="padding:7px 10px;margin:0 0 0 auto;max-width:85%;border-radius:12px 12px 4px 12px;background:var(--jc-gold);color:var(--jc-bg)"><?php esc_html_e( 'I have a question', 'telegram-sa' ); ?></div>
								</div>
							</div>
							<p class="description"><?php esc_html_e( 'Colors of the chat window. Leave a field empty (press “Default”) to use the standard palette.', 'telegram-sa' ); ?></p>
						</td>
					</tr>
					</table>
				</div>

				<div class="tgsa-tab" id="tgsa-tab-integrations">
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Contact Form 7</th>
						<td>
							<?php if ( $forms ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[cf7_enabled]" value="1" <?php checked( $o['cf7_enabled'] ); ?>> <?php esc_html_e( 'Send form submissions', 'telegram-sa' ); ?></label>
								<fieldset style="margin-top:8px">
									<?php foreach ( $forms as $form ) : ?>
										<label style="display:block;margin:4px 0">
											<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[cf7_forms][]" value="<?php echo (int) $form->ID; ?>" <?php checked( in_array( (int) $form->ID, $o['cf7_forms'], true ) ); ?>>
											<?php echo esc_html( $form->post_title ); ?>
										</label>
									<?php endforeach; ?>
									<p class="description"><?php esc_html_e( 'Nothing selected — all forms are sent.', 'telegram-sa' ); ?></p>
								</fieldset>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Contact Form 7 is not active or there are no forms.', 'telegram-sa' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">WooCommerce</th>
						<td>
							<?php if ( class_exists( 'WooCommerce' ) ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[woo_enabled]" value="1" <?php checked( $o['woo_enabled'] ); ?>> <?php esc_html_e( 'Send new orders', 'telegram-sa' ); ?></label>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'WooCommerce is not active.', 'telegram-sa' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Other forms (by email)', 'telegram-sa' ); ?></th>
						<td>
							<fieldset>
								<label style="display:block;margin:4px 0"><input type="radio" name="<?php echo esc_attr( $name ); ?>[mail_mode]" value="off" <?php checked( $o['mail_mode'], 'off' ); ?>> <?php esc_html_e( 'Off', 'telegram-sa' ); ?></label>
								<label style="display:block;margin:4px 0"><input type="radio" name="<?php echo esc_attr( $name ); ?>[mail_mode]" value="match" <?php checked( $o['mail_mode'], 'match' ); ?>> <?php esc_html_e( 'Only emails sent to these addresses:', 'telegram-sa' ); ?></label>
								<textarea name="<?php echo esc_attr( $name ); ?>[mail_to]" rows="3" class="large-text code" style="max-width:420px" placeholder="info@example.com&#10;*@example.com"><?php echo esc_textarea( $o['mail_to'] ); ?></textarea>
								<label style="display:block;margin:8px 0 4px"><input type="radio" name="<?php echo esc_attr( $name ); ?>[mail_mode]" value="any" <?php checked( $o['mail_mode'], 'any' ); ?>> <?php esc_html_e( 'All emails the site sends', 'telegram-sa' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Works with any form plugin that delivers submissions by email (WPForms, Elementor, Gravity Forms and others): the email is copied to Telegram. One address per line; *@example.com means any address of the domain. Enter the address your forms send to.', 'telegram-sa' ); ?></p>
							<p class="description"><?php esc_html_e( '“All emails” also copies messages to your customers, so use it with care. Password reset emails are never forwarded; Contact Form 7 and WooCommerce orders are not duplicated while their own switches above are on.', 'telegram-sa' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Custom form', 'telegram-sa' ); ?></th>
						<td>
							<code>[telegram_sa_form]</code>
							<p class="description"><?php echo wp_kses( __( 'Name, phone, message. Parameters: <code>title</code>, <code>button</code>, <code>success</code>, <code>subject</code> (heading in Telegram).', 'telegram-sa' ), self::html() ); ?></p>
							<p class="description"><?php echo esc_html__( 'From theme code:', 'telegram-sa' ); ?> <code>telegram_sa_send( $html );</code> <?php echo esc_html__( 'or', 'telegram-sa' ); ?> <code>do_action( 'telegram_sa_send', $html );</code></p>
						</td>
					</tr>
					</table>
				</div>


				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
