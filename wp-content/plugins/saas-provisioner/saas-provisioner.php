<?php
/**
 * Plugin Name: SaaS Provisioner
 * Plugin URI: https://github.com/cocodreamz87/wp-multisite-saas-starter
 * Description: Provisions a WordPress Multisite subsite from a Stripe Checkout subscription (test mode), and suspends or restores it with the subscription.
 * Version: 0.1.0
 * Author: Demetrius Moreland
 * Author URI: https://github.com/cocodreamz87
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: saas-provisioner
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Network: true
 *
 * @package SaasProvisioner
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
	exit;
}

define('SAAS_PROVISIONER_FILE', __FILE__);
define('SAAS_PROVISIONER_VERSION', '0.1.0');

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Stripe.php';
require_once __DIR__ . '/src/Store.php';
require_once __DIR__ . '/src/Provisioner.php';
require_once __DIR__ . '/src/Webhook.php';
require_once __DIR__ . '/src/Ui.php';
require_once __DIR__ . '/src/Plugin.php';

register_activation_hook(__FILE__, static function (): void {
	if (is_multisite()) {
		SaasProvisioner\Schema::install();
	}
});

add_action('plugins_loaded', static function (): void {
	if (!is_multisite()) {
		add_action('admin_notices', static function (): void {
			if (!current_user_can('activate_plugins')) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__('SaaS Provisioner requires WordPress Multisite.', 'saas-provisioner') . '</p></div>';
		});
		return;
	}

	(new SaasProvisioner\Plugin())->register();
});
