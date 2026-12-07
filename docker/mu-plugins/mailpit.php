<?php
/**
 * Plugin Name: Mailpit
 * Description: Sends wp_mail to Mailpit for local Docker. Do not copy this into production.
 *
 * @package SaasProvisioner
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
	exit;
}

add_action('phpmailer_init', static function ($phpmailer): void {
	if (!is_object($phpmailer) || !method_exists($phpmailer, 'isSMTP')) {
		return;
	}

	$phpmailer->isSMTP();
	$phpmailer->Host = 'mailpit';
	$phpmailer->Port = 1025;
	$phpmailer->SMTPAuth = false;
	$phpmailer->SMTPAutoTLS = false;
	$phpmailer->SMTPSecure = '';
});
