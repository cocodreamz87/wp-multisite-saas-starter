<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

final class Plugin {
	public function register(): void {
		Schema::install_if_needed();

		$webhook = new Webhook(
			new WpdbEventStore(),
			new WpProvisioner(),
			Settings::webhook_secret()
		);

		add_action('rest_api_init', static function () use ($webhook): void {
			$webhook->register_route();
		});

		(new Checkout())->register();
		(new NetworkAdmin())->register();
	}
}
