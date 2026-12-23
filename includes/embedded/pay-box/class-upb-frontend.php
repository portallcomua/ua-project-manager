<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPB_Frontend {

	private static $needed = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'shortcodes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'maybe_assets' ) );
		// Print modal + localized data before WordPress prints footer scripts (priority 20).
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 5 );
		add_action( 'admin_footer', array( __CLASS__, 'footer' ), 5 );
	}

	public static function shortcodes() {
		add_shortcode( 'universal_pay_box', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'upb_pay', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'upb_checkout', array( __CLASS__, 'shortcode' ) );
	}

	public static function require_assets() {
		self::$needed = true;
		self::enqueue_now();
	}

	public static function maybe_assets() {
		if ( UPB_Settings::get( 'load_everywhere' ) ) {
			self::$needed = true;
			self::enqueue_now();
		}
	}

	private static function enqueue_now() {
		wp_enqueue_style( 'upb-frontend', UPB_URL . 'assets/css/frontend.css', array(), UPB_VERSION );
		wp_enqueue_script( 'upb-frontend', UPB_URL . 'assets/js/frontend.js', array(), UPB_VERSION, true );
	}

	/**
	 * Приват Конверт доступний лише коли метод увімкнений для послуги
	 * та є коректне посилання послуги або глобальне посилання.
	 */
	private static function privat_is_ready( $svc ) {
		if ( ! is_array( $svc ) || empty( $svc['enabled'] ) || empty( $svc['privat_konvert_enabled'] ) ) {
			return false;
		}
		$url = ! empty( $svc['privat_konvert_url'] ) ? $svc['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' );
		return '' !== $url && (bool) wp_http_validate_url( $url );
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts( array(
			'id'          => '',
            'button'      => 'Придбати Преміум',
            'privat_only' => '0',
		), $atts );

		$id  = upb_service_id( $a['id'] );
		$svc = $id ? UPB_Services::get( $id ) : null;
		if ( ! $svc || empty( $svc['enabled'] ) ) {
			return '';
		}
		$is_privat_only = in_array( strtolower( (string) $a['privat_only'] ), array( '1', 'true', 'yes', 'on' ), true );
		if ( $is_privat_only && ! self::privat_is_ready( $svc ) ) {
			return '';
		}
		self::require_assets();

		$uid    = get_current_user_id();
		$st     = $uid ? UPB_Premium::state( $uid, $id ) : array( 'state' => 'guest', 'expires' => 0, 'days_left' => 0 );
		$term_d = (int) ( $svc['privat_konvert_term'] ?? $svc['days'] ?? 9999 );
		$term   = ( $term_d >= 9999 ) ? 'Безстроково' : UPB_Util::days_word( $term_d );

		ob_start();
		?>
		<div class="upb-card" data-upb-service="<?php echo esc_attr( $id ); ?>">
			<?php if ( 'expiring' === $st['state'] ) : ?>
				<div class="upb-warning">
					⚠️ Ваш тариф закінчується через <?php echo esc_html( UPB_Util::days_word( $st['days_left'] ) ); ?>.
					<a href="#" class="upb-link" data-upb-buy="<?php echo esc_attr( $id ); ?>" data-upb-privat-only="<?php echo ! empty( $a['privat_only'] ) ? '1' : '0'; ?>">Продовжити доступ</a>.
				</div>
			<?php endif; ?>

			<h3 class="upb-title"><?php echo esc_html( $svc['name'] ); ?></h3>
			<?php if ( '' !== ( $svc['price'] ?? '' ) ) : ?>
				<div class="upb-price"><?php echo esc_html( $svc['price'] ); ?></div>
			<?php endif; ?>
			<div class="upb-term">Термін доступу: <strong><?php echo esc_html( $term ); ?></strong></div>
			<?php if ( ! empty( $svc['description'] ) ) : ?>
				<div class="upb-desc"><?php echo nl2br( esc_html( $svc['description'] ) ); ?></div>
			<?php endif; ?>

			<?php if ( 'unlimited' === $st['state'] ) : ?>
				<div class="upb-status upb-status--ok">✅ PRO активний — безстроково</div>
			<?php elseif ( 'active' === $st['state'] ) : ?>
				<div class="upb-status upb-status--ok">✅ PRO активний до <?php echo esc_html( UPB_Util::fmt_ts( $st['expires'] ) ); ?></div>
			<?php elseif ( 'expiring' === $st['state'] ) : ?>
				<div class="upb-status upb-status--ok">✅ PRO активний до <?php echo esc_html( UPB_Util::fmt_ts( $st['expires'] ) ); ?></div>
				<button type="button" class="upb-btn" data-upb-buy="<?php echo esc_attr( $id ); ?>" data-upb-privat-only="<?php echo ! empty( $a['privat_only'] ) ? '1' : '0'; ?>">Продовжити Преміум</button>
			<?php else : ?>
				<button type="button" class="upb-btn" data-upb-buy="<?php echo esc_attr( $id ); ?>" data-upb-privat-only="<?php echo ! empty( $a['privat_only'] ) ? '1' : '0'; ?>"><?php echo esc_html( $a['button'] ); ?></button>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		return esc_url_raw( set_url_scheme( '//' . $host . $uri ) );
	}

	public static function footer() {
		if ( ! self::$needed ) {
			return;
		}
		$uid      = get_current_user_id();
		$user     = $uid ? get_userdata( $uid ) : null;
		$services = array();
		foreach ( UPB_Services::all() as $id => $svc ) {
			if ( empty( $svc['enabled'] ) ) {
				continue;
			}
			$state        = $uid ? UPB_Premium::state( $uid, $id ) : array( 'state' => 'free', 'days_left' => 0 );
			$can_buy      = in_array( $state['state'], array( 'free', 'expiring', 'guest' ), true );
			$checkout_url = $can_buy ? UPB_Freemius::checkout_url( $svc ) : '';
			if ( $checkout_url && $user && is_email( $user->user_email ) ) {
				$checkout_url = add_query_arg( array( 'user_email' => $user->user_email, 'readonly_user' => 'true' ), $checkout_url );
			}
			$privat_url = ! empty( $svc['privat_konvert_url'] ) ? $svc['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' );
			$privat_on  = ! empty( $svc['privat_konvert_enabled'] ) && '' !== $privat_url && (bool) wp_http_validate_url( $privat_url );
			$term_days  = (int) ( $svc['privat_konvert_term'] ?? $svc['days'] ?? 9999 );
			$pricing = UPB_Freemius::service_pricing( $svc );
			$price_amount = ! empty( $pricing['uah_price'] ) ? (float) $pricing['uah_price'] : (float) ( $pricing['usd_price'] ?? 0 );
			$price_currency = ! empty( $pricing['uah_price'] ) ? 'UAH' : 'USD';
			$price_discounted = $price_amount > 0 ? round( $price_amount * 0.8, 'USD' === $price_currency ? 2 : 0 ) : 0;
			$price_format = static function ( $amount, $currency ) {
				return 'USD' === $currency ? '$' . number_format_i18n( $amount, 2 ) : number_format_i18n( $amount, 0 ) . ' грн';
			};
			$services[ $id ] = array(
				'id'                   => (int) $id,
				'name'                 => $svc['name'],
				'price'                => $svc['price'],
				'state'                => $state['state'],
				'checkoutUrl'          => $checkout_url,
				'privatEnabled'        => $privat_on,
				'privatUrl'            => $privat_on ? esc_url_raw( $privat_url ) : '',
				'privatPayee'          => (string) ( ( $svc['privat_konvert_payee'] ?? '' ) ?: UPB_Settings::get( 'privat_default_payee' ) ),
				'privatDetails'        => (string) ( ( $svc['privat_konvert_details'] ?? '' ) ?: UPB_Settings::get( 'privat_default_details' ) ),
				'privatComment'        => $svc['privat_konvert_comment'] ?? 'email',
				'privatIdentity'       => $svc['privat_konvert_identity'] ?? 'email',
				'privatTermLabel'      => ( 30 === $term_days ) ? '1 місяць' : ( ( 365 === $term_days ) ? '1 рік' : 'Безстроково (9999 днів)' ),
				'privatBlockRussian'   => ! empty( $svc['privat_konvert_block_russian'] ),
				'privatPriceOriginal'  => $price_amount > 0 ? $price_format( $price_amount, $price_currency ) : '',
				'privatPriceDiscounted'=> $price_discounted > 0 ? $price_format( $price_discounted, $price_currency ) : '',
			);
		}
		wp_localize_script( 'upb-frontend', 'UPB', array(
			'loggedIn'    => (bool) $uid,
			'userEmail'   => ( $user && is_email( $user->user_email ) ) ? $user->user_email : '',
			'siteDomain'  => UPB_Freemius::normalize_domain( home_url( '/' ) ),
			'loginUrl'    => wp_login_url( self::current_url() ),
			'privatEndpoint' => rest_url( 'upb/v1/privat/request' ),
			'services'    => (object) $services,
		) );
		?>
		<div class="upb-modal" id="upb-modal" hidden>
			<div class="upb-modal__backdrop" data-upb-close></div>
			<div class="upb-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="upb-modal-title">
				<button type="button" class="upb-modal__x" data-upb-close aria-label="Закрити">&times;</button>
				<h3 class="upb-modal__title" id="upb-modal-title">Оплата: <span data-upb-svc></span></h3>
				<div class="upb-modal__msg" data-upb-msg hidden></div>
				<div class="upb-modal__body" data-upb-body>
					<div class="upb-modal__price" data-upb-price></div>
					<div data-upb-fs-box hidden style="margin-bottom:14px">
						<p>Швидка автоматична оплата через Freemius (PRO активується після підтвердження webhook).</p>
						<a class="upb-go upb-go--freemius" data-upb-freemius href="#" target="_blank" rel="noopener noreferrer">Оплатити через Freemius →</a>
					</div>
					<div data-upb-pk-box hidden style="margin-top:14px;padding-top:14px;border-top:1px solid #e2e8f0">
						<h4 style="margin:0 0 8px">Оплата через Приват Конверт (ручне підтвердження)</h4>
						<p style="margin:0 0 6px;font-size:13px" data-upb-pk-payee></p>
						<p style="margin:0 0 8px;font-size:13px;background:#f8fafc;padding:8px 10px;border-radius:6px" data-upb-pk-details></p>
						<p style="margin:0 0 8px;font-size:13px;font-weight:700;color:#166534" data-upb-pk-discount>Знижка 20% через Приват Конверт</p>
						<p style="margin:0 0 8px;font-size:12px;color:#475569">Термін доступу: <strong data-upb-pk-term></strong>. <em>Увага: PRO активується адміністратором після перевірки надходження коштів.</em></p>
						<form data-upb-pk-form>
							<label style="display:block;margin-bottom:8px;font-size:13px">
								<span data-upb-pk-id-label>Ваш email:</span>
								<input type="text" data-upb-pk-identity required style="width:100%;padding:8px;margin-top:4px;border:1px solid #cbd5e1;border-radius:6px">
							</label>
							<label data-upb-pk-email-wrap style="display:none;margin-bottom:8px;font-size:13px">Email покупця:
								<input type="email" data-upb-pk-email style="width:100%;padding:8px;margin-top:4px;border:1px solid #cbd5e1;border-radius:6px">
							</label>
							<div class="upb-pk-comment" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:8px 0 12px;padding:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px">
								<strong style="font-size:13px">Коментар до платежу:</strong>
								<code data-upb-pk-comment style="font-size:13px;white-space:normal;overflow-wrap:anywhere"></code>
								<button type="button" data-upb-pk-copy class="button" aria-label="Скопіювати коментар" title="Скопіювати коментар">
									<svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="8" y="8" width="13" height="13" rx="2"></rect><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"></path></svg>
								</button>
								<span data-upb-pk-copy-status style="font-size:12px;color:#15803d"></span>
							</div>
							<div data-upb-pk-crimea-wrap style="margin-bottom:10px;font-size:13px">
								<strong>Перевірка: Чий Крим?</strong><br>
								<label style="display:inline-block;margin-right:10px"><input type="radio" name="upb_crimea" value="ukrainian"> Український</label>
								<label style="display:inline-block;margin-right:10px"><input type="radio" name="upb_crimea" value="russian"> Російський</label>
								<label style="display:inline-block"><input type="radio" name="upb_crimea" value="crimean"> Кримський</label>
							</div>
							<button type="submit" class="upb-go" style="width:100%;background:#15803d;color:#fff;border:0;cursor:pointer">Підтвердити дані і перейти до оплати →</button>
						</form>
						<div data-upb-pk-feedback hidden style="margin-top:10px;padding:10px;border-radius:6px;font-size:13px"></div>
						<audio data-upb-pk-audio controls hidden style="width:100%;margin-top:8px"></audio>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
