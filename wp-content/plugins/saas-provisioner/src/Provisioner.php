<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

final class Order {
	public function __construct(
		public readonly string $email,
		public readonly string $name,
		public readonly string $site_title,
		public readonly string $plan_id,
		public readonly string $customer_id,
		public readonly string $subscription_id,
	) {
	}
}

/**
 * Path slug for a new subsite.
 */
final class Slug {
	private const RESERVED = [
		'wp-admin',
		'wp-content',
		'wp-includes',
		'wp-json',
		'feed',
	];

	public static function make(string $title): string {
		$slug = strtolower(trim($title));
		$slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
		$slug = trim($slug, '-');
		if ($slug === '') {
			$slug = 'site';
		}

		return substr($slug, 0, 30);
	}

	public static function unique(string $title, callable $taken): string {
		$base = self::make($title);
		$slug = $base;
		$i = 2;

		while (self::is_reserved($slug) || (bool) $taken($slug)) {
			$slug = $base . '-' . $i;
			$i++;
			if ($i > 50) {
				return $base . '-' . substr(hash('crc32b', $base), 0, 6);
			}
		}

		return $slug;
	}

	private static function is_reserved(string $slug): bool {
		return in_array($slug, self::RESERVED, true);
	}
}

/**
 * What a billing signal does to a tenant that is active, suspended, or canceled.
 * A late renewal must not bring back a site that was canceled.
 */
final class Lifecycle {
	public const ACTIVE = 'active';
	public const SUSPENDED = 'suspended';
	public const CANCELED = 'canceled';

	public static function next(string $current, string $signal): string {
		$current = self::normalize($current);

		return match ($signal) {
			'suspend' => $current === self::CANCELED ? self::CANCELED : self::SUSPENDED,
			'cancel' => self::CANCELED,
			'renew' => $current === self::CANCELED ? self::CANCELED : self::ACTIVE,
			'reactivate' => self::ACTIVE,
			default => $current,
		};
	}

	private static function normalize(string $status): string {
		return match ($status) {
			self::SUSPENDED, self::CANCELED => $status,
			default => self::ACTIVE,
		};
	}
}

interface Provisioner {
	public function provision(Order $order): int;

	public function apply(string $subscription_id, string $signal): bool;
}

final class WpProvisioner implements Provisioner {
	public function provision(Order $order): int {
		if ($order->subscription_id !== '') {
			$existing = Tenants::find_by_subscription($order->subscription_id);
			if (is_array($existing)) {
				return (int) $existing['blog_id'];
			}
		}

		$email = sanitize_email($order->email);
		if (!is_email($email)) {
			throw new \RuntimeException('A valid customer email is required.');
		}

		$title = sanitize_text_field($order->site_title);
		if ($title === '') {
			$title = 'New site';
		}

		$user = get_user_by('email', $email);
		$created_user = false;
		$password = '';

		if ($user instanceof \WP_User) {
			$user_id = (int) $user->ID;
			$login = (string) $user->user_login;
		} else {
			$password = wp_generate_password(24, true, true);
			$login = $this->unique_login($email);
			$created = wpmu_create_user($login, $password, $email);
			if (!$created) {
				throw new \RuntimeException('Could not create the site owner.');
			}
			$user_id = (int) $created;
			$created_user = true;
			wp_update_user([
				'ID' => $user_id,
				'display_name' => sanitize_text_field($order->name),
			]);
		}

		$domain = $this->network_domain();
		$slug = Slug::unique($title, static function (string $candidate) use ($domain): bool {
			return (bool) domain_exists($domain, '/' . $candidate . '/');
		});

		$blog_id = wpmu_create_blog(
			$domain,
			'/' . $slug . '/',
			$title,
			$user_id,
			['public' => 1],
			get_current_network_id()
		);

		if (is_wp_error($blog_id)) {
			throw new \RuntimeException($blog_id->get_error_message());
		}

		$blog_id = (int) $blog_id;
		add_user_to_blog($blog_id, $user_id, 'administrator');

		Tenants::insert([
			'blog_id' => $blog_id,
			'subscription_id' => $order->subscription_id,
			'customer_id' => $order->customer_id,
			'plan_id' => $order->plan_id,
			'email' => $email,
		]);

		$theme = Settings::theme();
		$this->allow_theme($theme);
		try {
			$this->seed_site($blog_id, $theme);
		} catch (\Throwable $error) {
			error_log('saas-provisioner seed: ' . $error->getMessage());
		}

		$this->send_welcome($order, $email, $login, $password, $created_user, $blog_id);

		return $blog_id;
	}

	public function apply(string $subscription_id, string $signal): bool {
		if ($subscription_id === '' || $signal === '') {
			return false;
		}

		$row = Tenants::find_by_subscription($subscription_id);
		if (!is_array($row)) {
			return false;
		}

		$current = (string) ($row['status'] ?? Lifecycle::ACTIVE);
		$next = Lifecycle::next($current, $signal);
		if ($next !== $current) {
			Tenants::set_status((int) $row['id'], $next);
		}

		update_blog_status((int) $row['blog_id'], 'archived', $next === Lifecycle::ACTIVE ? '0' : '1');

		return true;
	}

	private function network_domain(): string {
		if (defined('DOMAIN_CURRENT_SITE') && is_string(DOMAIN_CURRENT_SITE) && DOMAIN_CURRENT_SITE !== '') {
			return DOMAIN_CURRENT_SITE;
		}

		$host = wp_parse_url(network_home_url(), PHP_URL_HOST);
		$port = wp_parse_url(network_home_url(), PHP_URL_PORT);
		if (!is_string($host) || $host === '') {
			return 'localhost';
		}
		if (is_int($port)) {
			return $host . ':' . $port;
		}

		return $host;
	}

	private function allow_theme(string $theme): void {
		if ($theme === '') {
			return;
		}

		$allowed = get_site_option('allowedthemes');
		if (!is_array($allowed)) {
			$allowed = [];
		}
		if (!empty($allowed[$theme])) {
			return;
		}

		$allowed[$theme] = true;
		update_site_option('allowedthemes', $allowed);
	}

	private function seed_site(int $blog_id, string $theme): void {
		switch_to_blog($blog_id);
		try {
			if ($theme !== '' && wp_get_theme($theme)->exists()) {
				switch_theme($theme);
			}

			$page_id = wp_insert_post(
				[
					'post_type' => 'page',
					'post_status' => 'publish',
					'post_title' => 'Home',
					'post_name' => 'home',
					'post_content' => $this->starter_content($theme),
				],
				true
			);

			if (!is_wp_error($page_id) && (int) $page_id > 0) {
				update_option('show_on_front', 'page');
				update_option('page_on_front', (int) $page_id);
			}
		} finally {
			restore_current_blog();
		}
	}

	private function starter_content(string $theme): string {
		$fallback = "<!-- wp:paragraph -->\n<p>Welcome.</p>\n<!-- /wp:paragraph -->";
		if ($theme === '') {
			return $fallback;
		}

		$directory = wp_get_theme($theme)->get_stylesheet_directory();
		$path = rtrim((string) $directory, '/') . '/patterns/home.php';
		if (!is_readable($path)) {
			return $fallback;
		}

		$raw = (string) file_get_contents($path);
		$raw = preg_replace('/^<\?php.*?\?>\s*/s', '', $raw) ?? $raw;
		$raw = trim($raw);

		return $raw !== '' ? $raw : $fallback;
	}

	private function unique_login(string $email): string {
		$local = strstr($email, '@', true);
		$base = sanitize_user(is_string($local) ? $local : 'owner', true);
		if ($base === '') {
			$base = 'owner';
		}
		$base = substr($base, 0, 40);
		$login = $base;
		$i = 1;

		while (username_exists($login)) {
			$i++;
			$login = substr($base, 0, 50) . $i;
			if ($i > 40) {
				$login = substr($base, 0, 40) . wp_generate_password(4, false, false);
				break;
			}
		}

		return $login;
	}

	private function send_welcome(Order $order, string $email, string $login, string $password, bool $created_user, int $blog_id): void {
		$url = (string) get_site_url($blog_id);
		$sign_in = (string) get_site_url($blog_id, 'wp-login.php');
		$name = sanitize_text_field($order->name);
		if ($name === '') {
			$name = 'there';
		}

		$lines = [
			'Hi ' . $name . ',',
			'',
			'Your site is ready.',
			$url,
			'',
			'Sign in: ' . $sign_in,
			'Username: ' . $login,
		];

		if ($created_user && $password !== '') {
			$lines[] = 'Password: ' . $password;
		} else {
			$lines[] = 'Use the password already on this network.';
		}

		if ($order->plan_id !== '') {
			$lines[] = '';
			$lines[] = 'Plan: ' . $order->plan_id;
		}

		wp_mail($email, 'Your site is ready', implode("\n", $lines));
	}
}
