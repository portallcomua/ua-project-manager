<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius bridge without Freemius SDK.
 * Freemius sends signed webhooks; clients validate license keys against this Pay Box.
 */
class UPB_Freemius {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'license_cors' ), 10, 4 );
	}

	/** Allow browser extensions to call the public license-status endpoint. */
	public static function license_cors( $served, $result, $request, $server ) {
		if ( '/upb/v1/license/status' === $request->get_route() ) {
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Content-Type' );
		}
		return $served;
	}

	public static function routes() {
		register_rest_route( 'upb/v1', '/freemius/webhook/(?P<service_id>\\d+)', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'webhook' ),
		) );
		register_rest_route( 'upb/v1', '/license/status', array(
			'methods'             => array( 'GET', 'POST' ),
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'license_status' ),
		) );
	}

	private static function license_table() {
		global $wpdb;
		return $wpdb->prefix . 'upb_licenses';
	}

	private static function value( $array, $path, $default = '' ) {
		$parts = explode( '.', $path );
		$node  = $array;
		foreach ( $parts as $part ) {
			if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
				return $default;
			}
			$node = $node[ $part ];
		}
		return $node;
	}

	private static function timestamp( $value ) {
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$time = strtotime( $value );
			return $time ? $time : 0;
		}
		return 0;
	}

	/** Signed webhook endpoint. Product Secret Key is never sent to client apps. */
	public static function webhook( \WP_REST_Request $request ) {
		$service_id = absint( $request['service_id'] );
		$service    = UPB_Services::get( $service_id );
		if ( ! $service || empty( $service['freemius_secret_key'] ) ) {
			return new \WP_REST_Response( array( 'message' => 'Freemius integration is not configured.' ), 404 );
		}

		$raw       = $request->get_body();
		$signature = trim( (string) $request->get_header( 'x-signature' ) );
		$signature = preg_replace( '/^sha256=/i', '', $signature );
		$expected  = hash_hmac( 'sha256', $raw, $service['freemius_secret_key'] );
		if ( '' === $signature || ! hash_equals( $expected, $signature ) ) {
			return new \WP_REST_Response( array( 'message' => 'Invalid webhook signature.' ), 401 );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new \WP_REST_Response( array( 'message' => 'Invalid JSON payload.' ), 400 );
		}

		/*
		 * Freemius Event API: data may be an ID, an object, or an array.
		 * Full related entities (License, User, Payment) are supplied in
		 * the top-level "objects" map, keyed by type or entity ID.
		 */
		$event_data = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$objects    = isset( $data['objects'] ) && is_array( $data['objects'] ) ? $data['objects'] : array();

		$license = array();
		if ( isset( $event_data['license'] ) && is_array( $event_data['license'] ) ) {
			$license = $event_data['license'];
		} elseif ( isset( $data['license'] ) && is_array( $data['license'] ) ) {
			$license = $data['license'];
		} elseif ( isset( $objects['license'] ) && is_array( $objects['license'] ) ) {
			$license = $objects['license'];
		} elseif ( isset( $event_data['secret_key'], $event_data['id'] ) ) {
			$license = $event_data;
		} else {
			foreach ( $objects as $object ) {
				if ( is_array( $object ) && ! empty( $object['id'] ) && ! empty( $object['secret_key'] ) ) {
					$license = $object;
					break;
				}
			}
		}

		$payment = array();
		if ( isset( $event_data['payment'] ) && is_array( $event_data['payment'] ) ) {
			$payment = $event_data['payment'];
		} elseif ( isset( $objects['payment'] ) && is_array( $objects['payment'] ) ) {
			$payment = $objects['payment'];
		} else {
			foreach ( $objects as $object ) {
				if ( is_array( $object ) && isset( $object['license_id'] ) && isset( $object['plan_id'] ) ) {
					$payment = $object;
					break;
				}
			}
		}

		$user = array();
		if ( isset( $event_data['user'] ) && is_array( $event_data['user'] ) ) {
			$user = $event_data['user'];
		} elseif ( isset( $objects['user'] ) && is_array( $objects['user'] ) ) {
			$user = $objects['user'];
		} else {
			foreach ( $objects as $object ) {
				if ( is_array( $object ) && ! empty( $object['email'] ) ) {
					$user = $object;
					break;
				}
			}
		}

		$product_id = (string) self::value( $data, 'plugin_id', self::value( $license, 'plugin_id', '' ) );
		$plan_id    = (string) self::value(
			$license,
			'plan_id',
			self::value( $event_data, 'plan_id', self::value( $payment, 'plan_id', self::value( $data, 'plan_id', '' ) ) )
		);

		if ( '' !== $product_id && ! empty( $service['freemius_product_id'] ) && $product_id !== (string) $service['freemius_product_id'] ) {
			return new \WP_REST_Response( array( 'message' => 'Product ID does not match this Pay Box service.' ), 403 );
		}
		if ( '' !== $plan_id && ! empty( $service['freemius_plan_id'] ) && $plan_id !== (string) $service['freemius_plan_id'] ) {
			return new \WP_REST_Response( array( 'message' => 'Plan ID does not match this Pay Box service.' ), 403 );
		}

		$event = strtolower( (string) self::value( $data, 'type', self::value( $data, 'event.type', self::value( $data, 'action', $request->get_header( 'x-event' ) ) ) ) );

		$active_events = array( 'license.created', 'license.activated', 'license.updated', 'license.extended', 'license.shortened', 'license.plan.changed', 'payment.created', 'payment.dispute.won' );
		$revoked_events = array( 'license.cancelled', 'license.canceled', 'license.deactivated', 'license.expired', 'license.deleted', 'payment.refund', 'payment.dispute.closed', 'payment.dispute.lost' );
		if ( ! in_array( $event, $active_events, true ) && ! in_array( $event, $revoked_events, true ) ) {
			return new \WP_REST_Response( array( 'received' => true, 'ignored' => true, 'event' => $event ), 200 );
		}

		$license_id = (string) self::value(
			$license,
			'id',
			self::value( $event_data, 'license_id', self::value( $payment, 'license_id', self::value( $data, 'license_id', '' ) ) )
		);
		// For license.* events Freemius may put only the related entity ID in data.
		if ( '' === $license_id && isset( $data['data'] ) && is_scalar( $data['data'] ) && 0 < (int) $data['data'] && 0 === strpos( $event, 'license.' ) ) {
			$license_id = (string) absint( $data['data'] );
		}
		if ( '' === $license_id ) {
			return new \WP_REST_Response( array( 'message' => 'License ID is missing from the Freemius event.' ), 400 );
		}

		$license_state = strtolower( (string) self::value( $license, 'status', '' ) );
		$revoked = in_array( $event, $revoked_events, true )
			|| ! empty( $license['is_cancelled'] )
			|| ! empty( $license['is_deleted'] )
			|| ( array_key_exists( 'is_active', $license ) && false === (bool) $license['is_active'] )
			|| in_array( $license_state, array( 'cancelled', 'canceled', 'expired', 'inactive', 'deleted', 'revoked' ), true );

		$expires_value = self::value( $license, 'expiration', self::value( $license, 'expiration_date', self::value( $license, 'expires_at', null ) ) );
		$expires = null === $expires_value ? 0 : self::timestamp( $expires_value );
		if ( $expires && $expires <= time() ) {
			$revoked = true;
		}

		$key = (string) self::value( $license, 'secret_key', self::value( $license, 'license_key', self::value( $license, 'key', '' ) ) );
		$email = sanitize_email(
			(string) self::value(
				$user,
				'email',
				self::value( $data, 'user.email', self::value( $event_data, 'email', self::value( $license, 'email', '' ) ) )
			)
		);
		$env_raw = strtolower( (string) self::value( $data, 'environment', self::value( $event_data, 'environment', self::value( $payment, 'environment', '' ) ) ) );
		$is_sandbox = ! empty( $data['is_sandbox'] )
			|| ! empty( $event_data['is_sandbox'] )
			|| ! empty( $license['is_sandbox'] )
			|| ! empty( $payment['is_sandbox'] )
			|| 'sandbox' === $env_raw;
		$environment = $is_sandbox ? 'sandbox' : 'production';

		$paid_amount = (float) self::value( $payment, 'gross', self::value( $payment, 'amount', self::value( $event_data, 'gross', self::value( $event_data, 'amount', 0 ) ) ) );
		$paid_currency = strtoupper( sanitize_text_field( (string) self::value( $payment, 'currency', self::value( $event_data, 'currency', '' ) ) ) );

		$status = $revoked ? 'revoked' : 'active';

		global $wpdb;
		$table    = self::license_table();
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, email, expires, payment_amount, payment_currency FROM {$table} WHERE service_id=%d AND license_id=%s", $service_id, $license_id ) );
		if ( '' === $email && $existing && ! empty( $existing->email ) ) {
			$email = sanitize_email( $existing->email );
		}
		if ( null === $expires_value && $existing ) {
			$expires = (int) $existing->expires;
		}
		// Freemius license.updated events may not include payment details.
		// Preserve the original confirmed amount instead of overwriting it with zero.
		if ( $paid_amount <= 0 && $existing && (float) $existing->payment_amount > 0 ) {
			$paid_amount = (float) $existing->payment_amount;
			if ( '' === $paid_currency && ! empty( $existing->payment_currency ) ) {
				$paid_currency = (string) $existing->payment_currency;
			}
		}
		if ( '' === $email ) {
			return new \WP_REST_Response( array( 'message' => 'Purchaser email is missing from the Freemius license event.' ), 400 );
		}

		$record = array(
			'service_id'       => $service_id,
			'license_id'       => sanitize_text_field( $license_id ),
			'email'            => $email,
			'status'           => $status,
			'expires'          => $expires,
			'environment'      => $environment,
			'payment_amount'   => max( 0, $paid_amount ),
			'payment_currency' => substr( $paid_currency, 0, 10 ),
			'updated_at'       => current_time( 'mysql', true ),
		);

		if ( '' !== $key ) {
			$record['license_hash'] = hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
		} elseif ( ! $existing ) {
			$record['license_hash'] = '';
		}

		if ( $existing ) {
			$wpdb->update( $table, $record, array( 'id' => (int) $existing->id ) );
		} else {
			$record['created_at'] = current_time( 'mysql', true );
			$wpdb->insert( $table, $record );
		}

		// Notify the site owner only for a newly created, paid, production Freemius payment.
		if ( ! $revoked && ! $is_sandbox && 'payment.created' === $event && $paid_amount > 0 ) {
			$payment_event_id = (string) self::value( $data, 'id', self::value( $payment, 'id', $license_id ) );
			do_action( 'uapm_freemius_payment_received', $service_id, $email, $paid_amount, $paid_currency, $environment, $event, $license_id, $payment_event_id );
		}

		// Sandbox purchases never activate live ad renewals or accrue live referral commissions.
		if ( ! $revoked && ! $is_sandbox ) {
			if ( class_exists( '\\UAPM_Advertising' ) ) {
				\UAPM_Advertising::handle_freemius_license( $service_id, $email, $license_id, $paid_amount, $paid_currency );
			}
			if ( class_exists( '\\UAPM_Referrals' ) ) {
				\UAPM_Referrals::record_freemius_payment( $service_id, $email, $license_id, $paid_amount, $paid_currency, $payment );
			}
		} elseif ( $revoked && ! $is_sandbox && class_exists( '\\UAPM_Referrals' ) ) {
			\UAPM_Referrals::revoke_transaction( $license_id );
		}

		return new \WP_REST_Response(
			array(
				'received'       => true,
				'license_status' => $status,
				'license_id'     => sanitize_text_field( $license_id ),
				'lifetime'       => 0 === $expires,
				'environment'    => $environment,
				'sandbox'        => $is_sandbox,
			),
			200
		);
	}

	/** Check if email or domain is explicitly whitelisted on the Pay Box service. */
	public static function is_whitelisted( $service_id, $email = '', $domain = '' ) {
		$svc = UPB_Services::get( (int) $service_id );
		if ( ! $svc ) {
			return false;
		}

		// A project can have legacy duplicate Pay Box records with the same slug.
		// Resolve explicit whitelist entries across those records so the selected
		// payment-config record does not hide a whitelist saved on its duplicate.
		$matching_services = array( $svc );
		$service_slug = strtolower( trim( (string) ( $svc['slug'] ?? '' ) ) );
		if ( '' !== $service_slug ) {
			foreach ( UPB_Services::all() as $candidate_id => $candidate ) {
				if ( (int) $candidate_id === (int) $service_id || ! is_array( $candidate ) ) {
					continue;
				}
				if ( strtolower( trim( (string) ( $candidate['slug'] ?? '' ) ) ) !== $service_slug ) {
					continue;
				}
				if ( 'advertising' === ( $candidate['service_type'] ?? 'license' ) ) {
					continue;
				}
				$matching_services[] = $candidate;
			}
		}

		$email = strtolower( sanitize_email( (string) $email ) );
		if ( '' !== $email ) {
			foreach ( $matching_services as $candidate ) {
				if ( empty( $candidate['whitelist_emails'] ) ) {
					continue;
				}
				$list = preg_split( '/[\\r\\n,;\\s]+/', strtolower( (string) $candidate['whitelist_emails'] ) );
				if ( in_array( $email, array_filter( array_map( 'trim', (array) $list ) ), true ) ) {
					return true;
				}
			}
		}

		$domain = self::normalize_domain( $domain );
		if ( '' !== $domain ) {
			foreach ( $matching_services as $candidate ) {
				if ( empty( $candidate['whitelist_domains'] ) ) {
					continue;
				}
				$list = preg_split( '/[\\r\\n,;\\s]+/', strtolower( (string) $candidate['whitelist_domains'] ) );
				foreach ( (array) $list as $item ) {
					$clean = self::normalize_domain( $item );
					if ( '' !== $clean && $clean === $domain ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	public static function normalize_domain( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( strpos( $value, '://' ) === false ) {
			$value = 'https://' . $value;
		}
		$host = wp_parse_url( $value, PHP_URL_HOST );
		if ( ! $host ) {
			return '';
		}
		$host = strtolower( preg_replace( '/^www\./i', '', trim( $host, '.' ) ) );
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || preg_match( '/\.(?:local|test|localhost)$/', $host ) ) {
			return $host;
		}
		if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host ) ) {
			return '';
		}
		return $host;
	}

	/** Activate a confirmed Privat Konvert or gifted PRO license in upb_licenses. */
	public static function activate_manual_license( $service_id, $target, $type = 'email', $term_days = 9999, $amount = 0, $currency = 'UAH', $environment = 'privat_konvert', $purchaser_email = '' ) {
		global $wpdb;
		$service_id = absint( $service_id );
		$type       = ( 'domain' === $type ) ? 'domain' : 'email';
		$service    = UPB_Services::get( $service_id );
		$bound_domain = '';
		$buyer_email  = sanitize_email( (string) $purchaser_email );
		$domain_bound = 'domain' === $type
			&& $service
			&& 'ua-admin-menu' === ( $service['slug'] ?? '' )
			&& is_email( $buyer_email );

		if ( $domain_bound ) {
			$bound_domain = self::normalize_domain( $target );
			if ( '' === $bound_domain ) {
				return false;
			}

			// A purchaser may bind this license to only one public domain.
			$claimed_elsewhere = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM " . self::license_table() . " WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND domain<>'' AND LOWER(domain)<>LOWER(%s) AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','privat_konvert','manual','gift','whitelist','0','') OR environment IS NULL) LIMIT 1",
				$service_id,
				$buyer_email,
				$bound_domain,
				time()
			) );
			if ( $claimed_elsewhere ) {
				return false;
			}
			$target_key = strtolower( $buyer_email );
		} else {
			$target_key = ( 'domain' === $type )
				? ( ( $d = self::normalize_domain( $target ) ) ? 'domain:' . $d : '' )
				: strtolower( sanitize_email( (string) $target ) );
		}

		if ( ! $service_id || '' === $target_key ) {
			return false;
		}
		$term_days  = (int) $term_days;
		$expires    = ( $term_days <= 0 || $term_days >= 9999 ) ? 0 : ( time() + ( $term_days * DAY_IN_SECONDS ) );
		$license_id = sanitize_key( $environment ) . '_' . substr( md5( $service_id . '|' . $target_key . ( $domain_bound ? '|' . $bound_domain : '' ) ), 0, 12 );
		$table      = self::license_table();
		$existing   = $wpdb->get_row( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND license_id=%s LIMIT 1",
			$service_id,
			$target_key,
			$license_id
		) );
		$record = array(
			'service_id'       => $service_id,
			'license_id'       => $license_id,
			'email'            => $target_key,
			'status'           => 'active',
			'expires'          => $expires,
			'environment'      => sanitize_key( $environment ),
			'payment_amount'   => max( 0, (float) $amount ),
			'payment_currency' => substr( strtoupper( sanitize_text_field( (string) $currency ) ), 0, 10 ),
			'updated_at'       => current_time( 'mysql', true ),
		);
		if ( $domain_bound ) {
			// Keep the purchaser email on the domain-bound row: the same buyer
			// can use a localhost copy, while production access remains bound
			// to this one public domain.
			$record['domain'] = $bound_domain;
		}
		if ( $existing ) {
			$wpdb->update( $table, $record, array( 'id' => (int) $existing->id ) );
		} else {
			$record['license_hash'] = '';
			$record['created_at']   = current_time( 'mysql', true );
			$wpdb->insert( $table, $record );
		}
		return true;
	}

	/** Revoke manual/Privat Konvert license in upb_licenses. */
	public static function revoke_manual_license( $service_id, $target, $type = 'email', $purchaser_email = '' ) {
		global $wpdb;
		$service_id = absint( $service_id );
		$service    = UPB_Services::get( $service_id );
		$buyer_email = sanitize_email( (string) $purchaser_email );
		if ( 'domain' === $type && $service && 'ua-admin-menu' === ( $service['slug'] ?? '' ) && is_email( $buyer_email ) ) {
			$domain = self::normalize_domain( $target );
			if ( '' === $domain ) {
				return false;
			}
			$table = self::license_table();
			return false !== $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET status='revoked', updated_at=%s WHERE service_id=%d AND ((LOWER(email)=LOWER(%s) AND LOWER(domain)=LOWER(%s)) OR LOWER(email)=LOWER(%s)) AND environment IN ('privat_konvert','manual','whitelist','gift')",
				current_time( 'mysql', true ),
				$service_id,
				$buyer_email,
				$domain,
				'domain:' . $domain
			) );
		}

		$target_key = ( 'domain' === $type )
			? ( ( $d = self::normalize_domain( $target ) ) ? 'domain:' . $d : '' )
			: strtolower( sanitize_email( (string) $target ) );
		if ( ! $service_id || '' === $target_key ) {
			return false;
		}
		$table = self::license_table();
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status='revoked', updated_at=%s WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND environment IN ('privat_konvert','manual','whitelist','gift')",
			current_time( 'mysql', true ),
			$service_id,
			$target_key
		) );
	}

	/**
	 * Resolve a paid Freemius purchase for one HumHub production domain.
	 * Used by the FB-to-HumHub Reposter Pay Box service (service ID 67).
	 */
	public static function get_email_domain_bound_license( $service_id, $email, $domain ) {
		global $wpdb;
		$service_id = absint( $service_id );
		$email      = sanitize_email( (string) $email );
		$domain     = self::normalize_domain( $domain );
		if ( ! $service_id || ! is_email( $email ) || '' === $domain ) {
			return null;
		}
		if ( self::is_whitelisted( $service_id, $email, $domain ) ) {
			return (object) array( 'status' => 'active', 'expires' => 0, 'environment' => 'whitelist' );
		}

		$table = self::license_table();
		$valid = "service_id=%d AND LOWER(email)=LOWER(%s) AND status='active' AND payment_amount>0 AND (expires=0 OR expires>%d) AND environment IN ('production','live')";
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE {$valid} AND LOWER(domain)=LOWER(%s) ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, $email, time(), $domain
		) );
		if ( $row ) {
			return $row;
		}

		$claimed_elsewhere = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE {$valid} AND domain<>'' AND LOWER(domain)<>LOWER(%s) LIMIT 1",
			$service_id, $email, time(), $domain
		) );
		if ( $claimed_elsewhere ) {
			return null;
		}

		$candidate = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, status, expires, environment FROM {$table} WHERE {$valid} AND domain='' ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, $email, time()
		) );
		if ( ! $candidate ) {
			return null;
		}

		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET domain=%s, updated_at=%s WHERE id=%d AND domain=''",
			$domain, current_time( 'mysql', true ), (int) $candidate->id
		) );
		if ( false !== $updated && 1 === (int) $updated ) {
			unset( $candidate->id );
			return $candidate;
		}

		return $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE {$valid} AND LOWER(domain)=LOWER(%s) ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, $email, time(), $domain
		) );
	}

	/** Return the newest currently valid license for a purchaser email and service. */
	public static function get_email_license( $service_id, $email ) {
		global $wpdb;
		$email = sanitize_email( (string) $email );
		if ( ! $service_id || ! is_email( $email ) ) {
			return null;
		}
		if ( self::is_whitelisted( $service_id, $email, '' ) ) {
			return (object) array( 'status' => 'active', 'expires' => 0, 'environment' => 'whitelist' );
		}
		$table = self::license_table();
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','privat_konvert','manual','gift','whitelist','0','') OR environment IS NULL) ORDER BY updated_at DESC, id DESC LIMIT 1",
			(int) $service_id, $email, time()
		) );
	}

	/**
	 * Resolve a license bound to exactly one production domain.
	 *
	 * The first authenticated purchaser email to check a valid UA Admin Menu
	 * Freemius license claims the current domain. Further administrators on
	 * that domain are authorized by the domain column, while another production
	 * domain cannot reuse the same license.
	 */
	public static function get_domain_bound_license( $service_id, $domain, $email = '' ) {
		global $wpdb;
		$service_id = absint( $service_id );
		$domain     = self::normalize_domain( $domain );
		$email      = sanitize_email( (string) $email );
		if ( ! $service_id || '' === $domain ) {
			return null;
		}
		if ( self::is_whitelisted( $service_id, '', $domain ) ) {
			return (object) array( 'status' => 'active', 'expires' => 0, 'environment' => 'whitelist' );
		}

		$table = self::license_table();
		$valid = "service_id=%d AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','privat_konvert','manual','gift','whitelist','0','') OR environment IS NULL)";

		// Already claimed: every administrator on the licensed domain passes.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE {$valid} AND LOWER(domain)=LOWER(%s) ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, time(), $domain
		) );
		if ( $row ) {
			return $row;
		}

		// Backward compatibility for existing Privat Konvert domain licenses.
		$legacy = self::get_domain_license( $service_id, $domain );
		if ( $legacy ) {
			return $legacy;
		}

		if ( ! is_email( $email ) ) {
			return null;
		}

		// Never let an email that already owns a different production domain
		// claim a second one, even if another unused license row exists.
		$claimed_elsewhere = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND domain<>'' AND LOWER(domain)<>LOWER(%s) AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','privat_konvert','manual','gift','whitelist','0','') OR environment IS NULL) LIMIT 1",
			$service_id, $email, $domain, time()
		) );
		if ( $claimed_elsewhere ) {
			return null;
		}

		// First activation binds the paid email license to this site's domain.
		$candidate = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, status, expires, environment FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND domain='' AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','manual','gift','0','') OR environment IS NULL) ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, $email, time()
		) );
		if ( ! $candidate ) {
			return null;
		}

		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET domain=%s, updated_at=%s WHERE id=%d AND domain=''",
			$domain, current_time( 'mysql', true ), (int) $candidate->id
		) );
		if ( false !== $updated && 1 === (int) $updated ) {
			unset( $candidate->id );
			return $candidate;
		}

		// Another request may have claimed it concurrently; re-check this domain.
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE {$valid} AND LOWER(domain)=LOWER(%s) ORDER BY updated_at DESC, id DESC LIMIT 1",
			$service_id, time(), $domain
		) );
	}

	/** Return the newest currently valid license for a domain and service. */
	public static function get_domain_license( $service_id, $domain ) {
		global $wpdb;
		$domain = self::normalize_domain( $domain );
		if ( ! $service_id || '' === $domain ) {
			return null;
		}
		if ( self::is_whitelisted( $service_id, '', $domain ) ) {
			return (object) array( 'status' => 'active', 'expires' => 0, 'environment' => 'whitelist' );
		}
		$table = self::license_table();
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND status='active' AND (expires=0 OR expires>%d) AND (environment IN ('production','live','privat_konvert','manual','gift','whitelist','0','') OR environment IS NULL) ORDER BY updated_at DESC, id DESC LIMIT 1",
			(int) $service_id, 'domain:' . $domain, time()
		) );
	}

	public static function is_email_active( $service_id, $email ) {
		return (bool) self::get_email_license( $service_id, $email );
	}

	public static function is_domain_active( $service_id, $domain ) {
		return (bool) self::get_domain_license( $service_id, $domain );
	}

	/**
	 * Public PRO status check.
	 * Supports purchaser email, normalized site domain, or legacy license key.
	 */
	public static function license_status( \WP_REST_Request $request ) {
		$service_param = sanitize_text_field( (string) $request->get_param( 'service' ) );
		$service_id    = upb_service_id( $service_param );
		if ( ! $service_id ) {
			return new \WP_REST_Response( array( 'valid' => false, 'message' => 'Service is required.' ), 400 );
		}

		$email  = sanitize_email( (string) $request->get_param( 'email' ) );
		$domain = self::normalize_domain( (string) $request->get_param( 'domain' ) );
		global $wpdb;
		$table = self::license_table();

		$service = UPB_Services::get( $service_id );
		if ( $service && 'ua-admin-menu' === ( $service['slug'] ?? '' ) ) {
			$row = UPB_Premium::is_local_domain( $domain )
				? ( ( $email && is_email( $email ) ) ? self::get_email_license( $service_id, $email ) : null )
				: self::get_domain_bound_license( $service_id, $domain, $email );
			return new \WP_REST_Response( array(
				'valid'       => (bool) $row,
				'status'      => $row ? $row->status : 'not_found',
				'expires'     => $row && (int) $row->expires ? (int) $row->expires : 0,
				'lifetime'    => $row ? ( 0 === (int) $row->expires ) : false,
				'environment' => $row && ! empty( $row->environment ) ? $row->environment : 'production',
				'method'      => 'domain',
			), 200 );
		}

		if ( 67 === (int) $service_id && $email && is_email( $email ) ) {
			if ( '' === $domain ) {
				return new \\WP_REST_Response( array( 'valid' => false, 'status' => 'domain_required', 'message' => 'HumHub domain is required for this product.' ), 200 );
			}
			$row = self::get_email_domain_bound_license( $service_id, $email, $domain );
			return new \\WP_REST_Response( array(
				'valid'       => (bool) $row,
				'status'      => $row ? $row->status : 'not_found_or_already_bound',
				'expires'     => $row && (int) $row->expires ? (int) $row->expires : 0,
				'lifetime'    => $row ? ( 0 === (int) $row->expires ) : false,
				'environment' => $row && ! empty( $row->environment ) ? $row->environment : 'production',
				'method'      => 'email_domain',
			), 200 );
		}

		if ( $email && is_email( $email ) ) {
			$row = self::get_email_license( $service_id, $email );
			if ( ! $row && $domain ) {
				$row = self::get_domain_license( $service_id, $domain );
			}
			$valid = (bool) $row;
			return new \WP_REST_Response( array(
				'valid'       => (bool) $valid,
				'status'      => $row ? $row->status : 'not_found',
				'expires'     => $row && (int) $row->expires ? (int) $row->expires : 0,
				'lifetime'    => $row ? ( 0 === (int) $row->expires ) : false,
				'environment' => $row && ! empty( $row->environment ) ? $row->environment : 'production',
				'method'      => 'email',
			), 200 );
		}

		if ( '' !== $domain ) {
			$row = self::get_domain_license( $service_id, $domain );
			$valid = (bool) $row;
			return new \WP_REST_Response( array(
				'valid'       => (bool) $valid,
				'status'      => $row ? $row->status : 'not_found',
				'expires'     => $row && (int) $row->expires ? (int) $row->expires : 0,
				'lifetime'    => $row ? ( 0 === (int) $row->expires ) : false,
				'environment' => $row && ! empty( $row->environment ) ? $row->environment : 'production',
				'method'      => 'domain',
			), 200 );
		}

		$key = trim( (string) $request->get_param( 'license_key' ) );
		if ( '' === $key ) {
			return new \WP_REST_Response( array( 'valid' => false, 'message' => 'A valid purchaser email or domain is required.' ), 400 );
		}

		$hash = hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT status, expires, environment FROM {$table} WHERE service_id=%d AND license_hash=%s AND (environment IN ('production','live','privat_konvert','0','') OR environment IS NULL) ORDER BY id DESC LIMIT 1",
			$service_id,
			$hash
		) );
		$valid = $row && 'active' === $row->status && ( ! (int) $row->expires || (int) $row->expires > time() );
		return new \WP_REST_Response( array(
			'valid'       => (bool) $valid,
			'status'      => $row ? $row->status : 'not_found',
			'expires'     => $row && (int) $row->expires ? (int) $row->expires : 0,
			'lifetime'    => $row ? ( 0 === (int) $row->expires ) : false,
			'environment' => $row && ! empty( $row->environment ) ? $row->environment : 'production',
			'method'      => 'license_key',
		), 200 );
	}

	/** Fetch live NBU USD->UAH exchange rate (cached 6h). */
	public static function nbu_usd_rate( $force = false ) {
		$cached = get_transient( 'uapm_nbu_usd_rate' );
		if ( ! $force && is_numeric( $cached ) && (float) $cached > 0 ) {
			return (float) $cached;
		}
		$nbu = wp_remote_get(
			'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?valcode=USD&json',
			array( 'timeout' => 12, 'headers' => array( 'Accept' => 'application/json' ) )
		);
		if ( ! is_wp_error( $nbu ) && 200 === (int) wp_remote_retrieve_response_code( $nbu ) ) {
			$rates = json_decode( wp_remote_retrieve_body( $nbu ), true );
			if ( is_array( $rates ) && ! empty( $rates[0]['rate'] ) ) {
				$rate = (float) $rates[0]['rate'];
				if ( $rate > 0 ) {
					set_transient( 'uapm_nbu_usd_rate', $rate, 6 * HOUR_IN_SECONDS );
					return $rate;
				}
			}
		}
		return is_numeric( $cached ) ? (float) $cached : 0.0;
	}

	/** Build the standard hosted checkout URL from the configured product and plan. */
	public static function checkout_url( $service ) {
		if ( empty( $service['freemius_product_id'] ) || empty( $service['freemius_plan_id'] ) ) {
			return '';
		}
		if ( ! empty( $service['freemius_checkout_url'] ) ) {
			return esc_url_raw( $service['freemius_checkout_url'] );
		}
		return 'https://checkout.freemius.com/plugin/' . rawurlencode( $service['freemius_product_id'] ) . '/plan/' . rawurlencode( $service['freemius_plan_id'] ) . '/';
	}

	/** Return cached or live Freemius pricing + NBU UAH conversion. */
	public static function service_pricing( $service, $force = false ) {
		$empty = array( 'currency' => '', 'usd_price' => 0, 'uah_price' => 0, 'exchange_rate' => 0, 'updated_at' => 0, 'plan_title' => '', 'error' => '' );
		$cache = ! empty( $service['freemius_price_cache'] ) && is_array( $service['freemius_price_cache'] )
			? wp_parse_args( $service['freemius_price_cache'], $empty ) : $empty;
		if ( empty( $service['freemius_product_id'] ) || empty( $service['freemius_plan_id'] ) ) {
			return $cache;
		}
		if ( ! $force && ! empty( $cache['updated_at'] ) && ( time() - (int) $cache['updated_at'] ) < 12 * HOUR_IN_SECONDS ) {
			return $cache;
		}
		$token = trim( (string) ( $service['freemius_api_token'] ?? '' ) );
		$headers = array( 'Accept' => 'application/json' );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$url = sprintf(
			'https://api.freemius.com/v1/products/%s/plans/%s/pricing.json?count=50',
			rawurlencode( $service['freemius_product_id'] ),
			rawurlencode( $service['freemius_plan_id'] )
		);
		$response = wp_remote_get( $url, array( 'timeout' => 15, 'headers' => $headers ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			// Also try plugins endpoint if products endpoint denied without Bearer or returned 404.
			$alt = sprintf(
				'https://api.freemius.com/v1/plugins/%s/plans/%s/pricing.json?count=50',
				rawurlencode( $service['freemius_product_id'] ),
				rawurlencode( $service['freemius_plan_id'] )
			);
			$response2 = wp_remote_get( $alt, array( 'timeout' => 15, 'headers' => $headers ) );
			if ( ! is_wp_error( $response2 ) && 200 === (int) wp_remote_retrieve_response_code( $response2 ) ) {
				$response = $response2;
			} else {
				if ( $force ) {
					$cache['error'] = is_wp_error( $response ) ? $response->get_error_message() : ( 'HTTP ' . (int) wp_remote_retrieve_response_code( $response ) );
				}
				return $cache;
			}
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$rows = isset( $data['pricing'] ) && is_array( $data['pricing'] ) ? $data['pricing'] : array();
		if ( isset( $data['lifetime_price'] ) || isset( $data['annual_price'] ) || isset( $data['monthly_price'] ) ) {
			$rows = array( $data );
		} elseif ( isset( $data['pricing']['lifetime_price'] ) || isset( $data['pricing']['annual_price'] ) ) {
			$rows = array( $data['pricing'] );
		}

		$selected = null;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$p_val = (float) ( $row['lifetime_price'] ?? $row['annual_price'] ?? $row['monthly_price'] ?? 0 );
			if ( $p_val <= 0 ) {
				continue;
			}
			$currency = strtoupper( sanitize_text_field( isset( $row['currency'] ) ? $row['currency'] : '' ) );
			if ( 'USD' === $currency ) {
				$selected = $row;
				break;
			}
			if ( null === $selected ) {
				$selected = $row;
			}
		}
		if ( ! is_array( $selected ) ) {
			return $cache;
		}

		$amount   = (float) ( $selected['lifetime_price'] ?? $selected['annual_price'] ?? $selected['monthly_price'] ?? 0 );
		$currency = strtoupper( sanitize_text_field( isset( $selected['currency'] ) ? $selected['currency'] : 'USD' ) );
		if ( $amount <= 0 ) {
			return $cache;
		}

		$rate = self::nbu_usd_rate( $force );
		if ( $rate <= 0 && ! empty( $cache['exchange_rate'] ) ) {
			$rate = (float) $cache['exchange_rate'];
		}
		$uah = ( 'USD' === $currency && $rate > 0 ) ? (int) ( ceil( ( $amount * $rate ) / 10 ) * 10 ) : ( ( 'UAH' === $currency ) ? (int) ceil( $amount ) : (int) $cache['uah_price'] );

		$new_cache = array(
			'currency'      => $currency,
			'usd_price'     => 'USD' === $currency ? $amount : 0,
			'uah_price'     => $uah,
			'exchange_rate' => $rate,
			'updated_at'    => time(),
			'plan_title'    => sanitize_text_field( (string) ( $data['plan']['title'] ?? $cache['plan_title'] ?? '' ) ),
			'error'         => '',
		);
		$all = UPB_Services::all();
		$id  = isset( $service['id'] ) ? (int) $service['id'] : 0;
		if ( $id && isset( $all[ $id ] ) ) {
			$all[ $id ]['freemius_price_cache'] = $new_cache;
			$display_usd = 'USD' === $currency ? ( '$' . number_format( $amount, 2, '.', '' ) ) : ( number_format( $amount, 2, '.', '' ) . ' ' . $currency );
			$all[ $id ]['price'] = $display_usd . ( $uah ? ' / ' . number_format( $uah, 0, '.', ' ' ) . ' грн' : '' );
			if ( empty( $all[ $id ]['freemius_checkout_url'] ) ) {
				$all[ $id ]['freemius_checkout_url'] = self::checkout_url( $all[ $id ] );
			}
			update_option( 'upb_services', $all, false );
		}
		return $new_cache;
	}
}
