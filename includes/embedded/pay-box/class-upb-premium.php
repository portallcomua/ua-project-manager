<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPB_Premium {

	/** Чи має користувач чинний PRO (Freemius, підтверджений Privat Konvert або Білий лист). */
	public static function is_active( $user_id, $service_id ) {
		$st = self::state( (int) $user_id, (int) $service_id );
		return in_array( $st['state'], array( 'active', 'expiring', 'unlimited' ), true );
	}

	public static function state( $user_id, $service_id ) {
		$out     = array( 'state' => 'free', 'expires' => 0, 'days_left' => 0 );
		$user    = $user_id ? get_userdata( (int) $user_id ) : null;
		$email   = ( $user && is_email( $user->user_email ) ) ? $user->user_email : '';
		$domain  = UPB_Freemius::normalize_domain( home_url( '/' ) );
		$license = $email ? UPB_Freemius::get_email_license( (int) $service_id, $email ) : null;
		if ( ! $license && $domain ) {
			$license = UPB_Freemius::get_domain_license( (int) $service_id, $domain );
		}
		if ( ! $license || 'active' !== $license->status ) {
			return $out;
		}
		$exp = (int) $license->expires;
		if ( $exp && $exp <= time() ) {
			return $out;
		}
		if ( 0 === $exp ) {
			$out['state'] = 'unlimited';
			return $out;
		}
		$out['expires']   = $exp;
		$out['days_left'] = (int) ceil( ( $exp - time() ) / DAY_IN_SECONDS );
		$out['state']     = $out['days_left'] <= (int) UPB_Settings::get( 'warn_days' ) ? 'expiring' : 'active';
		return $out;
	}
}
