<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPB_Settings {

	public static function defaults() {
		return array(
			'warn_days'              => 10,
			'load_everywhere'        => 0,
			'delete_data'            => 0,
			'privat_default_url'     => '',
			'privat_default_payee'   => '',
			'privat_default_details'    => 'Вкажіть у коментарі до переказу ваш email або домен сайту.',
			'privat_default_details_en' => 'Please include your purchase email address or website domain in the payment comment.',
			'privat_block_message'   => 'Оплата відхилена: доступ не надається особам, які заперечують територіальну цілісність України.',
			'privat_block_audio_url' => '',
		);
	}

	public static function all() {
		return wp_parse_args( get_option( 'upb_settings', array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}
}
