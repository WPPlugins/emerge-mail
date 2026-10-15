<?php
/**
 * Plugin Name:       Emerge Mail
 * Plugin URI:        https://emerge-email.com/wp-mail/
 * Description:       Route wp_mail through Gmail, Microsoft, SendGrid, Mailgun, Amazon SES, Brevo, or any SMTP server. OAuth or bring-your-own-key, with multi-mailbox failover.
 * Version:           1.5.9
 * Requires at least: 5.9
 * Tested up to:      7.1.3
 * Requires PHP:      8.1
 * Author:            Redigit
 * Author URI:        https://redigit.net/
 * License:           GPL-2.0-or-later
 * Text Domain:       emerge-mail
 */

defined( 'ABSPATH' ) || exit;

define( 'EMERGE_MAIL_VERSION', '1.5.9' );
define( 'EMERGE_MAIL_FILE', __FILE__ );
define( 'EMERGE_MAIL_PATH', plugin_dir_path( __FILE__ ) );
define( 'EMERGE_MAIL_URL', plugin_dir_url( __FILE__ ) );
define( 'EMERGE_MAIL_OAUTH_BASE_URL', 'https://app.emerge-email.com' );

require_once EMERGE_MAIL_PATH . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( Emerge_Mail\Plugin::class, 'on_activation' ) );

Emerge_Mail\Plugin::instance()->init();
