<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST: перевірка PRO та оплати (Freemius + Privat Konvert) для сайтів, плагінів, Android та Chrome.
 */
class UPB_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function api_key() {
		$k = get_option( 'upb_api_key' );
		if ( ! $k ) {
			$k = wp_generate_password( 32, false, false );
			update_option( 'upb_api_key', $k, false );
		}
		return $k;
	}

	public static function routes() {
		register_rest_route( 'upb/v1', '/service', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'service' ) ) );
		register_rest_route( 'upb/v1', '/status', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'status' ) ) );
		register_rest_route( 'upb/v1', '/privat/request', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'privat_request' ) ) );
		register_rest_route(
			'upb/v1',
			'/check',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'check' ),
			)
		);
	}

	private static function svc_by_param( \WP_REST_Request $req ) {
		$slug = sanitize_text_field( (string) $req->get_param( 'service' ) );
		$sid  = upb_service_id( $slug );
		return $sid ? UPB_Services::get( $sid ) : null;
	}

	public static function project_id_for_service( $service_id ) {
		$map = get_option( 'uapm_paybox_project_map', array() );
		if ( is_array( $map ) ) {
			foreach ( $map as $pid => $sid ) {
				if ( (int) $sid === (int) $service_id ) {
					return (int) $pid;
				}
			}
		}
		// Fallback to the canonical project/service slug when the legacy map is absent.
		$service = UPB_Services::get( (int) $service_id );
		if ( $service && ! empty( $service['slug'] ) && class_exists( '\\UAPM_Projects' ) ) {
			$project = \UAPM_Projects::get_by_slug( $service['slug'] );
			if ( $project && ! empty( $project->id ) ) {
				return (int) $project->id;
			}
		}
		return 0;
	}

	/** GET service — публічні дані проєкту для вікна оплати. */
	public static function service( \WP_REST_Request $req ) {
		$svc = self::svc_by_param( $req );
		if ( ! $svc ) {
			return new \WP_REST_Response( array( 'message' => 'Послугу зі вказаним slug не знайдено в Pay Box.' ), 404 );
		}
		$enabled     = ! empty( $svc['enabled'] );
		$pricing     = UPB_Freemius::service_pricing( $svc );
		$checkout    = $enabled ? UPB_Freemius::checkout_url( $svc ) : '';
		$buyer_email = sanitize_email( (string) $req->get_param( 'email' ) );
		if ( $checkout && is_email( $buyer_email ) ) {
			$checkout = add_query_arg( array( 'user_email' => $buyer_email, 'readonly_user' => 'true' ), $checkout );
		}
		$locale = sanitize_text_field( (string) $req->get_param( 'locale' ) );
		$is_uk  = 0 === strpos( strtolower( $locale ), 'uk' );
		$price_display = $is_uk && ! empty( $pricing['uah_price'] )
			? number_format( (float) $pricing['uah_price'], 0, '.', ' ' ) . ' грн'
			: ( ! empty( $pricing['usd_price'] )
				? chr( 36 ) . number_format( (float) $pricing['usd_price'], 2, '.', '' )
				: (string) ( $svc['price'] ?? '' ) );
		if ( $is_uk && empty( $pricing['uah_price'] ) && empty( $pricing['usd_price'] ) ) {
			$raw_price = (string) ( $svc['price'] ?? '' );
			if ( preg_match( '/(?:\\$|USD)/i', $raw_price ) ) {
				$raw_amount = (float) preg_replace( '/[^0-9.]/', '', $raw_price );
				$rate = UPB_Freemius::nbu_usd_rate();
				if ( $raw_amount > 0 && $rate > 0 ) {
					$price_display = number_format( ceil( ( $raw_amount * $rate ) / 10 ) * 10, 0, '.', ' ' ) . ' грн';
				}
			}
		}
		$privat_url = ! empty( $svc['privat_konvert_url'] ) ? $svc['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' );
		$privat_ready = $enabled && ! empty( $svc['privat_konvert_enabled'] ) && '' !== $privat_url;
		$privat_details = (string) ( $svc['privat_konvert_details'] ?: UPB_Settings::get( 'privat_default_details' ) );
		if ( ! $is_uk ) {
			$privat_details = (string) ( ( $svc['privat_konvert_details_en'] ?? '' ) ?: UPB_Settings::get( 'privat_default_details_en' ) );
			if ( '' === trim( $privat_details ) ) {
				$privat_details = 'Please include your purchase email address or website domain in the payment comment.';
			}
		}
		return new \WP_REST_Response(
			array(
				'id'                   => (int) $svc['id'],
				'enabled'              => $enabled,
				'slug'                 => $svc['slug'],
				'name'                 => $svc['name'],
				'price'                => $price_display,
				'price_usd'            => (float) $pricing['usd_price'],
				'price_uah'            => (int) $pricing['uah_price'],
				'currency'             => $pricing['currency'],
				'exchange_rate'        => (float) $pricing['exchange_rate'],
				'price_updated'        => (int) $pricing['updated_at'],
				'payment_mode'         => $svc['payment_mode'] ?? 'freemius',
				'url'                  => $checkout,
				'checkout_url'         => $checkout,
				'privat_enabled'       => $privat_ready,
				'privat_url'           => $privat_ready ? esc_url_raw( $privat_url ) : '',
				'privat_payee'         => (string) ( $svc['privat_konvert_payee'] ?: UPB_Settings::get( 'privat_default_payee' ) ),
				'privat_details'       => $privat_details,
				'privat_comment'       => $svc['privat_konvert_comment'] ?? 'email',
				'privat_identity'      => $svc['privat_konvert_identity'] ?? 'email',
				'privat_term'          => (int) ( $svc['privat_konvert_term'] ?? 9999 ),
				'privat_block_russian' => ! empty( $svc['privat_konvert_block_russian'] ),
				'days'                 => (int) ( $svc['days'] ?? 9999 ),
				'lifetime'             => ! empty( $svc['freemius_product_id'] ) && ! empty( $svc['freemius_plan_id'] ),
			),
			200
		);
	}

	/** GET status — стан PRO по email або домену. */
	public static function status( \WP_REST_Request $req ) {
		$svc    = self::svc_by_param( $req );
		$email       = sanitize_email( (string) $req->get_param( 'email' ) );
		// Canonical parameter is "domain"; accept legacy "site" from older clients.
		$domain_value = (string) $req->get_param( 'domain' );
		if ( '' === trim( $domain_value ) ) {
			$domain_value = (string) $req->get_param( 'site' );
		}
		$domain = UPB_Freemius::normalize_domain( $domain_value );
		if ( ! $svc || ( ! is_email( $email ) && '' === $domain ) ) {
			return new \WP_REST_Response( array( 'state' => 'free', 'premium' => false, 'message' => 'Valid purchaser email or domain is required.' ), 200 );
		}
		$license = is_email( $email ) ? UPB_Freemius::get_email_license( (int) $svc['id'], $email ) : null;
		if ( ! $license && '' !== $domain ) {
			$license = UPB_Freemius::get_domain_license( (int) $svc['id'], $domain );
		}
		$expires   = $license ? (int) $license->expires : 0;
		$days_left = $expires ? (int) ceil( ( $expires - time() ) / DAY_IN_SECONDS ) : 0;
		return new \WP_REST_Response( array(
			'state'        => $license ? ( $expires ? 'active' : 'unlimited' ) : 'free',
			'premium'      => (bool) $license,
			'expires'      => $expires,
			'days_left'    => $days_left,
			'lifetime'     => $license ? ( 0 === $expires ) : false,
			'environment'  => $license && ! empty( $license->environment ) ? $license->environment : 'production',
			'checkout_url' => UPB_Freemius::checkout_url( $svc ),
		), 200 );
	}

	/**
	 * POST /upb/v1/privat/request
	 * Перевірка «Чий Крим?» та реєстрація заявки на оплату через Приват Конверт.
	 * PRO активується одразу після переходу до оплати; адміністратор перевіряє надходження та за потреби скасовує доступ.
	 */
	public static function privat_request( \WP_REST_Request $req ) {
		$svc = self::svc_by_param( $req );
		if ( ! $svc || empty( $svc['enabled'] ) || empty( $svc['privat_konvert_enabled'] ) ) {
			return new \WP_REST_Response( array( 'blocked' => false, 'message' => 'Оплата через Приват Конверт для цієї послуги недоступна.' ), 404 );
		}

		$privat_url = ! empty( $svc['privat_konvert_url'] ) ? $svc['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' );
		if ( '' === $privat_url || ! wp_http_validate_url( $privat_url ) ) {
			return new \WP_REST_Response( array( 'blocked' => false, 'message' => 'Посилання Приват Конверта не налаштоване.' ), 400 );
		}

		if ( ! empty( $svc['privat_konvert_block_russian'] ) ) {
			$answer = mb_strtolower( trim( sanitize_text_field( (string) $req->get_param( 'crimea' ) ) ), 'UTF-8' );
			$allowed = array( 'ukrainian', 'український', 'україна', 'ua' );
			if ( ! in_array( $answer, $allowed, true ) ) {
				$msg   = ! empty( $svc['block_message'] ) ? $svc['block_message'] : (string) UPB_Settings::get( 'privat_block_message' );
				$audio = ! empty( $svc['block_audio_url'] ) ? $svc['block_audio_url'] : (string) UPB_Settings::get( 'privat_block_audio_url' );
				return new \WP_REST_Response(
					array(
						'blocked'   => true,
						'message'   => $msg ?: 'Оплата заблокована.',
						'audio_url' => esc_url_raw( $audio ),
					),
					403
				);
			}
		}

		$identity_mode = sanitize_key( $svc['privat_konvert_identity'] ?? 'email' );
		if ( ! in_array( $identity_mode, array( 'domain', 'email', 'domain_email' ), true ) ) $identity_mode = 'email';
		$raw_identity  = trim( sanitize_text_field( (string) $req->get_param( 'identity' ) ) );
		$buyer_email   = sanitize_email( (string) $req->get_param( 'email' ) );

		if ( in_array( $identity_mode, array( 'domain', 'domain_email' ), true ) ) {
			$target = UPB_Freemius::normalize_domain( $raw_identity );
			if ( '' === $target ) {
				return new \WP_REST_Response( array( 'message' => 'Вкажіть коректний домен сайту (наприклад, mysite.com.ua).' ), 400 );
			}
			if ( 'domain_email' === $identity_mode && ! is_email( $buyer_email ) ) {
				return new \WP_REST_Response( array( 'message' => 'Вкажіть коректний email покупця.' ), 400 );
			}
		} else {
			$target = sanitize_email( $raw_identity ?: $buyer_email );
			if ( ! is_email( $target ) ) {
				return new \WP_REST_Response( array( 'message' => 'Вкажіть коректний email покупця.' ), 400 );
			}
			$buyer_email = $target;
		}

		$project_id = self::project_id_for_service( (int) $svc['id'] );
		$pricing    = UPB_Freemius::service_pricing( $svc );
		$raw_price  = (string) ( $svc['price'] ?? '0' );
		$amount     = 0.0;
		$currency   = 'UAH';
		if ( ! empty( $pricing['uah_price'] ) ) {
			$amount = (float) $pricing['uah_price'];
		} elseif ( ! empty( $pricing['usd_price'] ) ) {
			$amount = (float) $pricing['usd_price'];
			$currency = 'USD';
		} else {
			$amount = (float) preg_replace( '/[^0-9.]/', '', $raw_price );
			if ( preg_match( '/(?:\\$|USD)/i', $raw_price ) ) {
				$rate = UPB_Freemius::nbu_usd_rate();
				if ( $rate > 0 ) {
					$amount = ceil( ( $amount * $rate ) / 10 ) * 10;
				} else {
					$currency = 'USD';
				}
			}
		}
		if ( $amount <= 0 ) {
			return new \WP_REST_Response( array( 'message' => 'Не вдалося визначити вартість послуги. Перевірте ціну або Freemius Plan у Pay Box.' ), 400 );
		}
		// Privat Konvert has a fixed 20% discount. The buyer enters this exact
		// discounted amount manually in the envelope; Freemius pricing is unchanged.
		$discount_percent = 20;
		$amount = round( $amount * ( 100 - $discount_percent ) / 100, 'USD' === $currency ? 2 : 0 );
		if ( $amount <= 0 ) {
			return new \WP_REST_Response( array( 'message' => 'Сума після застосування знижки некоректна.' ), 400 );
		}
		$payment_id = 0;
		if ( $project_id && class_exists( '\\UAPM_Payments' ) ) {
			$created = \UAPM_Payments::create_request( array(
				'project_id'        => $project_id,
				'customer_email'    => $buyer_email,
				'activation_target' => $target,
				'activation_type'   => in_array( $identity_mode, array( 'domain', 'domain_email' ), true ) ? 'domain' : 'email',
				'amount'            => $amount,
				'currency'          => $currency,
				'payment_method'    => 'privat_envelope',
				'activate_immediately' => true,
			) );
			if ( ! is_wp_error( $created ) ) {
				$payment_id = (int) $created;
			}
		}

		$locale = strtolower( sanitize_text_field( (string) $req->get_param( 'locale' ) ) );
		$details = (string) ( $svc['privat_konvert_details'] ?: UPB_Settings::get( 'privat_default_details' ) );
		if ( 0 !== strpos( $locale, 'uk' ) ) {
			$details = (string) ( ( $svc['privat_konvert_details_en'] ?? '' ) ?: UPB_Settings::get( 'privat_default_details_en' ) );
			if ( '' === trim( $details ) ) {
				$details = 'Please include your purchase email address or website domain in the payment comment.';
			}
		}
		$term = (int) ( $svc['privat_konvert_term'] ?? 9999 );
		$term_label = ( 30 === $term ) ? '1 місяць' : ( ( 365 === $term ) ? '1 рік' : 'Безстроково (9999 днів)' );
		$comment_mode = sanitize_key( $svc['privat_konvert_comment'] ?? 'email' );
		if ( ! in_array( $comment_mode, array( 'domain', 'email', 'domain_email' ), true ) ) $comment_mode = 'email';
		if ( 'domain_email' === $comment_mode ) {
			$comment_identity = trim( $buyer_email . ' — ' . $target, ' —' );
		} else {
			$comment_identity = ( 'domain' === $comment_mode ) ? $target : ( $buyer_email ?: $target );
		}
		$payment_comment = $comment_identity . ' — ' . sanitize_text_field( (string) ( $svc['name'] ?? 'Плагін' ) );

		return new \WP_REST_Response(
			array(
				'ok'          => true,
				'payment_id'  => $payment_id,
				'payment_url' => esc_url_raw( $privat_url ),
				'payee'       => (string) ( $svc['privat_konvert_payee'] ?: UPB_Settings::get( 'privat_default_payee' ) ),
				'details'     => $details,
				'target'      => $target,
				'comment'     => $payment_comment,
				'term_label'  => $term_label,
				'payment_amount' => $amount,
				'payment_currency' => $currency,
				'discount_percent' => $discount_percent,
				'notice'      => 'Знижка ' . $discount_percent . '%. До сплати: ' . number_format_i18n( $amount, 'USD' === $currency ? 2 : 0 ) . ' ' . ( 'USD' === $currency ? 'USD' : 'грн' ) . '. PRO активовано одразу. Перейдіть за посиланням Приват Конверт і вкажіть у коментарі: ' . $payment_comment . '. Адміністратор перевірить оплату; якщо кошти не надійдуть, доступ буде скасовано.',
			),
			200
		);
	}

	public static function check( \WP_REST_Request $req ) {
		$key = (string) $req->get_param( 'api_key' );
		if ( ! $key || ! hash_equals( self::api_key(), $key ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid api_key' ), 403 );
		}
		$sid = upb_service_id( sanitize_text_field( (string) $req->get_param( 'service' ) ) );
		if ( ! $sid ) {
			return new \WP_REST_Response( array( 'error' => 'service not found' ), 404 );
		}
		$user = get_user_by( 'login', sanitize_user( (string) $req->get_param( 'username' ), true ) );
		if ( ! $user ) {
			return new \WP_REST_Response( array( 'error' => 'user not found' ), 404 );
		}
		$st = UPB_Premium::state( $user->ID, $sid );
		return new \WP_REST_Response(
			array(
				'premium'    => in_array( $st['state'], array( 'active', 'expiring', 'unlimited' ), true ),
				'state'      => $st['state'],
				'expires_at' => $st['expires'] ? gmdate( 'c', $st['expires'] ) : null,
				'days_left'  => $st['days_left'],
			),
			200
		);
	}
}
