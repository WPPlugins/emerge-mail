<?php
/**
 * Plugin Name:       Emerge Mail – SMTP, Newsletters & Email Marketing
 * Plugin URI:        https://emerge-email.com/wp-mail/
 * Description:       Send WordPress email and newsletters through your own Gmail, Microsoft 365, SES or SMTP with a free Emerge account — with bounce handling, tracking and contacts built in.
 * Version:           2.0.0
 * Requires at least: 5.9
 * Tested up to:      7.1
 * Requires PHP:      8.1
 * Author:            Redigit
 * Author URI:        https://redigit.net/
 * License:           GPL-2.0-or-later
 * Text Domain:       emerge-mail
 */

defined( 'ABSPATH' ) || exit;

define( 'EMERGE_MAIL_VERSION', '2.0.0' );
define( 'EMERGE_MAIL_FILE', __FILE__ );
define( 'EMERGE_MAIL_PATH', plugin_dir_path( __FILE__ ) );
define( 'EMERGE_MAIL_URL', plugin_dir_url( __FILE__ ) );
define( 'EMERGE_MAIL_OAUTH_BASE_URL', 'https://app.emerge-email.com' );

require_once EMERGE_MAIL_PATH . 'includes/class-plugin.php';
require_once EMERGE_MAIL_PATH . 'includes/class-campaigns-module.php';

register_activation_hook( __FILE__, array( Emerge_Mail\Plugin::class, 'on_activation' ) );
register_deactivation_hook( __FILE__, array( Emerge_Mail\Plugin::class, 'on_deactivation' ) );

Emerge_Mail\Plugin::instance()->init();
// Newsletters & campaigns (the former Emerge Campaigns plugin), when enabled.
Emerge_Mail\Campaigns_Module::load();
