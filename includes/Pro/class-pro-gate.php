<?php

namespace Emerge_Mail\Pro;

defined( 'ABSPATH' ) || exit;

/**
 * Single gate for every pro-only feature in Emerge Mail.
 *
 * Currently returns true whenever the `EMERGE_MAIL_PRO` constant is truthy
 * (or undefined — pre-subscription-infra default is "everything on"). When
 * the subscription-key infrastructure ships later, the body of `is_enabled`
 * is the only thing that needs to change; every caller already routes
 * through here.
 *
 * The filter hook gives users an override knob during dev / testing
 * without redefining the constant.
 */
class Pro_Gate {

	public static function is_enabled(): bool {
		$enabled = defined( 'EMERGE_MAIL_PRO' ) ? (bool) constant( 'EMERGE_MAIL_PRO' ) : true;

		/**
		 * Filters whether Emerge Mail's pro features are active. Used as the
		 * single gate for the send-error logger, the bounce classifier, and
		 * any future subscription-gated feature.
		 *
		 * @param bool $enabled
		 */
		return (bool) apply_filters( 'emerge_mail_pro_enabled', $enabled );
	}
}
