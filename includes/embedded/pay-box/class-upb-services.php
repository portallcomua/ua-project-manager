<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Зберігання "Послуг" (товарів) в опції upb_services.
 */
class UPB_Services {

	public static function all() {
		$all = get_option( 'upb_services', array() );
		return is_array( $all ) ? $all : array();
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ (int) $id ] ) ? $all[ (int) $id ] : null;
	}

	public static function defaults() {
		return array(
			'service_type'                => 'license',
			'slug'                        => '',
			'name'                        => '',
			'price'                       => '',
			'description'                 => '',
			'payment_mode'                => 'freemius',
			'freemius_product_id'         => '',
			'freemius_plan_id'            => '',
			'freemius_checkout_url'       => '',
			'freemius_secret_key'         => '',
			'freemius_api_token'          => '',
			'privat_konvert_enabled'      => 0,
			'privat_konvert_url'          => '',
			'privat_konvert_payee'        => '',
			'privat_konvert_details'      => '',
			'privat_konvert_details_en'   => '',
			'privat_konvert_comment'      => 'email',
			'privat_konvert_identity'     => 'email',
			'privat_konvert_term'         => 9999,
			'privat_konvert_block_russian'=> 1,
			'block_message'               => '',
			'block_audio_url'             => '',
			'whitelist_emails'            => '',
			'whitelist_domains'           => '',
			'days'                        => 9999,
			'enabled'                     => 1,
		);
	}

	/** Санітизація даних з форми. */
	public static function sanitize( $in ) {
		$in   = wp_unslash( $in );
		$days = isset( $in['days'] ) ? absint( $in['days'] ) : 0;
		if ( $days < 1 ) {
			$days = 9999;
		}
		if ( $days > 9999 ) {
			$days = 9999;
		}
		$term = isset( $in['privat_konvert_term'] ) ? absint( $in['privat_konvert_term'] ) : 9999;
		if ( ! in_array( $term, array( 30, 365, 9999 ), true ) ) {
			$term = 9999;
		}
		$mode = sanitize_key( $in['payment_mode'] ?? '' );
		if ( ! in_array( $mode, array( 'freemius', 'privat', 'both' ), true ) ) {
			$has_fs = ! empty( $in['freemius_product_id'] ) || ! empty( $in['freemius_plan_id'] );
			$has_pk = ! empty( $in['privat_konvert_enabled'] );
			$mode = ( $has_fs && $has_pk ) ? 'both' : ( $has_pk ? 'privat' : 'freemius' );
		}
		$identity_mode = sanitize_key( $in['privat_konvert_identity'] ?? 'email' );
		if ( ! in_array( $identity_mode, array( 'domain', 'email', 'domain_email' ), true ) ) $identity_mode = 'email';
		$comment_mode = $identity_mode; // One buyer identity setting drives both license binding and payment comment.
		return array(
			'service_type'                 => in_array( sanitize_key( $in['service_type'] ?? 'license' ), array( 'license', 'advertising' ), true ) ? sanitize_key( $in['service_type'] ?? 'license' ) : 'license',
			'slug'                         => sanitize_title( isset( $in['slug'] ) ? $in['slug'] : '' ),
			'name'                         => sanitize_text_field( isset( $in['name'] ) ? $in['name'] : '' ),
			'price'                        => sanitize_text_field( isset( $in['price'] ) ? $in['price'] : '' ),
			'description'                  => sanitize_textarea_field( isset( $in['description'] ) ? $in['description'] : '' ),
			'payment_mode'                 => $mode,
			'freemius_product_id'          => sanitize_text_field( isset( $in['freemius_product_id'] ) ? $in['freemius_product_id'] : '' ),
			'freemius_plan_id'             => sanitize_text_field( isset( $in['freemius_plan_id'] ) ? $in['freemius_plan_id'] : '' ),
			'freemius_checkout_url'        => esc_url_raw( trim( isset( $in['freemius_checkout_url'] ) ? $in['freemius_checkout_url'] : '' ), array( 'http', 'https' ) ),
			'freemius_secret_key'          => sanitize_text_field( isset( $in['freemius_secret_key'] ) ? $in['freemius_secret_key'] : '' ),
			'freemius_api_token'           => sanitize_text_field( isset( $in['freemius_api_token'] ) ? $in['freemius_api_token'] : '' ),
			'privat_konvert_enabled'       => ( ! empty( $in['privat_konvert_enabled'] ) || in_array( $mode, array( 'privat', 'both' ), true ) ) ? 1 : 0,
			'privat_konvert_url'           => esc_url_raw( trim( isset( $in['privat_konvert_url'] ) ? $in['privat_konvert_url'] : '' ), array( 'http', 'https' ) ),
			'privat_konvert_payee'         => sanitize_text_field( isset( $in['privat_konvert_payee'] ) ? $in['privat_konvert_payee'] : '' ),
			'privat_konvert_details'       => sanitize_textarea_field( isset( $in['privat_konvert_details'] ) ? $in['privat_konvert_details'] : '' ),
			'privat_konvert_details_en'    => sanitize_textarea_field( isset( $in['privat_konvert_details_en'] ) ? $in['privat_konvert_details_en'] : '' ),
			'privat_konvert_comment'       => $comment_mode,
			'privat_konvert_identity'      => $identity_mode,
			'privat_konvert_term'          => $term,
			'privat_konvert_block_russian' => ! empty( $in['privat_konvert_block_russian'] ) ? 1 : 0,
			'block_message'                => sanitize_textarea_field( isset( $in['block_message'] ) ? $in['block_message'] : '' ),
			'block_audio_url'              => esc_url_raw( trim( isset( $in['block_audio_url'] ) ? $in['block_audio_url'] : '' ), array( 'http', 'https' ) ),
			'whitelist_emails'             => sanitize_textarea_field( isset( $in['whitelist_emails'] ) ? $in['whitelist_emails'] : '' ),
			'whitelist_domains'            => sanitize_textarea_field( isset( $in['whitelist_domains'] ) ? $in['whitelist_domains'] : '' ),
			'days'                         => $days,
			'enabled'                      => ! empty( $in['enabled'] ) ? 1 : 0,
		);
	}

	/** Пошук проекту за slug плагіна. */
	public static function by_slug( $slug ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}
		$best = null;
		$best_score = -1;
		foreach ( self::all() as $svc ) {
			if ( ( $svc['service_type'] ?? 'license' ) !== 'license' ) { continue; }
			if ( isset( $svc['slug'] ) && $svc['slug'] === $slug ) {
				$score = 0;
				if ( ! empty( $svc['enabled'] ) ) { $score += 10; }
				if ( ! empty( $svc['freemius_product_id'] ) && ! empty( $svc['freemius_plan_id'] ) && ! empty( $svc['freemius_secret_key'] ) ) { $score += 50; }
				if ( ! empty( $svc['privat_konvert_enabled'] ) && ! empty( $svc['privat_konvert_url'] ) ) { $score += 20; }
				if ( $score > $best_score ) {
					$best = $svc;
					$best_score = $score;
				}
			}
		}
		return $best;
	}

	/** Пошук послуги за точною назвою (без урахування регістру). */
	public static function by_name( $name ) {
		$needle = mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) $name ) ), 'UTF-8' );
		if ( '' === $needle ) {
			return null;
		}
		foreach ( self::all() as $svc ) {
			if ( ( $svc['service_type'] ?? 'license' ) !== 'license' ) {
				continue;
			}
			$svc_name = mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) ( $svc['name'] ?? '' ) ) ), 'UTF-8' );
			if ( $svc_name === $needle ) {
				return $svc;
			}
		}
		return null;
	}

	/** Автореєстрація проекту іншим плагіном (ідемпотентно). Повертає ID. */
	public static function register( $slug, $name, array $extra = array() ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return 0;
		}
		$exists = self::by_slug( $slug );
		if ( $exists ) {
			return (int) $exists['id'];
		}
		$data = wp_parse_args( $extra, self::defaults() );
		$data['slug'] = $slug;
		$data['name'] = sanitize_text_field( $name );
		return self::save( 0, $data );
	}

	/** Створення / оновлення. Повертає ID. */
	public static function save( $id, array $data ) {
		$all = self::all();
		$id  = (int) $id;
		if ( $id < 1 ) {
			$id = max( 1, (int) get_option( 'upb_next_id', 1 ) );
			while ( isset( $all[ $id ] ) ) {
				$id++;
			}
			update_option( 'upb_next_id', $id + 1, false );
		}
		$data['id'] = $id;
		$all[ $id ] = $data;
		update_option( 'upb_services', $all, false );
		return $id;
	}

	public static function delete( $id ) {
		$all = self::all();
		unset( $all[ (int) $id ] );
		update_option( 'upb_services', $all, false );
	}
}
