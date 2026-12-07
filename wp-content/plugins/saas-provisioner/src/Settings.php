<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Network settings: Stripe test keys, the theme new sites use, and plans.
 */
final class Settings {
	public const OPTION = 'saas_provisioner_settings';

	/**
	 * @return array{secret_key:string,webhook_secret:string,theme:string,plans:array<int,array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}>}
	 */
	public static function defaults(): array {
		return [
			'secret_key' => '',
			'webhook_secret' => '',
			'theme' => 'local-service',
			'plans' => [
				[
					'id' => 'starter',
					'name' => 'Starter',
					'price_id' => '',
					'amount' => '$39',
					'interval' => 'month',
					'blurb' => 'A hosted site on the Local Service theme.',
				],
				[
					'id' => 'studio',
					'name' => 'Studio',
					'price_id' => '',
					'amount' => '$79',
					'interval' => 'month',
					'blurb' => 'The same theme, for a longer engagement.',
				],
			],
		];
	}

	/**
	 * @return array{secret_key:string,webhook_secret:string,theme:string,plans:array<int,array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}>}
	 */
	public static function all(): array {
		if (!function_exists('get_site_option')) {
			return self::defaults();
		}

		$stored = get_site_option(self::OPTION, null);
		if (!is_array($stored)) {
			return self::defaults();
		}

		return self::normalize($stored);
	}

	/**
	 * @param array<mixed> $stored
	 * @return array{secret_key:string,webhook_secret:string,theme:string,plans:array<int,array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}>}
	 */
	public static function normalize(array $stored): array {
		$plans = [];
		$seen = [];
		$raw_plans = $stored['plans'] ?? [];

		if (is_array($raw_plans)) {
			foreach ($raw_plans as $plan) {
				if (!is_array($plan)) {
					continue;
				}
				$normalized = self::normalize_plan($plan);
				if ($normalized['id'] === '' || $normalized['name'] === '') {
					continue;
				}
				if (isset($seen[$normalized['id']])) {
					$normalized['id'] = substr($normalized['id'], 0, 60) . '-' . (count($plans) + 1);
				}
				$seen[$normalized['id']] = true;
				$plans[] = $normalized;
			}
		}

		return [
			'secret_key' => Stripe::is_test_key((string) ($stored['secret_key'] ?? '')) ? (string) $stored['secret_key'] : '',
			'webhook_secret' => Stripe::is_webhook_secret((string) ($stored['webhook_secret'] ?? '')) ? (string) $stored['webhook_secret'] : '',
			'theme' => self::theme_slug((string) ($stored['theme'] ?? 'local-service')),
			'plans' => $plans,
		];
	}

	/**
	 * @param array<mixed> $plan
	 * @return array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}
	 */
	public static function normalize_plan(array $plan): array {
		$name = self::line((string) ($plan['name'] ?? ''), 80);
		$id = strtolower((string) ($plan['id'] ?? ''));
		$id = preg_replace('/[^a-z0-9_-]/', '', $id) ?? '';
		$id = trim($id, '-_');
		if ($id === '' && $name !== '') {
			$id = Slug::make($name);
		}

		$interval = (string) ($plan['interval'] ?? 'month');
		if ($interval !== 'year') {
			$interval = 'month';
		}

		return [
			'id' => substr($id, 0, 64),
			'name' => $name,
			'price_id' => self::price_id((string) ($plan['price_id'] ?? '')),
			'amount' => self::line((string) ($plan['amount'] ?? ''), 24),
			'interval' => $interval,
			'blurb' => self::line((string) ($plan['blurb'] ?? ''), 180),
		];
	}

	public static function theme_slug(string $value): string {
		$value = strtolower(trim($value));
		$value = preg_replace('/[^a-z0-9_-]+/', '-', $value) ?? '';
		$value = trim($value, '-');
		if ($value === '') {
			return 'local-service';
		}

		return substr($value, 0, 80);
	}

	public static function price_id(string $value): string {
		$value = trim($value);
		if (preg_match('/^price_[A-Za-z0-9]+$/', $value) !== 1 || strlen($value) > 80) {
			return '';
		}

		return $value;
	}

	public static function theme(): string {
		return self::all()['theme'];
	}

	/**
	 * @return array<int,array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}>
	 */
	public static function plans(): array {
		return self::all()['plans'];
	}

	/**
	 * @return array{id:string,name:string,price_id:string,amount:string,interval:string,blurb:string}|null
	 */
	public static function plan(string $id): ?array {
		$id = strtolower($id);
		foreach (self::plans() as $plan) {
			if ($plan['id'] === $id) {
				return $plan;
			}
		}

		return null;
	}

	public static function secret_key(): string {
		$configured = self::configured('SAAS_STRIPE_SECRET_KEY', 'STRIPE_SECRET_KEY');
		if (Stripe::is_test_key($configured)) {
			return $configured;
		}

		return self::all()['secret_key'];
	}

	public static function webhook_secret(): string {
		$configured = self::configured('SAAS_STRIPE_WEBHOOK_SECRET', 'STRIPE_WEBHOOK_SECRET');
		if (Stripe::is_webhook_secret($configured)) {
			return $configured;
		}

		return self::all()['webhook_secret'];
	}

	public static function secret_source(): string {
		if (Stripe::is_test_key(self::configured('SAAS_STRIPE_SECRET_KEY', 'STRIPE_SECRET_KEY'))) {
			return 'environment';
		}

		return self::all()['secret_key'] !== '' ? 'saved' : '';
	}

	public static function webhook_source(): string {
		if (Stripe::is_webhook_secret(self::configured('SAAS_STRIPE_WEBHOOK_SECRET', 'STRIPE_WEBHOOK_SECRET'))) {
			return 'environment';
		}

		return self::all()['webhook_secret'] !== '' ? 'saved' : '';
	}

	private static function configured(string $constant, string $env): string {
		if (defined($constant)) {
			$value = constant($constant);
			if (is_string($value) && $value !== '') {
				return $value;
			}
		}

		$from_env = getenv($env);
		if (is_string($from_env) && $from_env !== '') {
			return $from_env;
		}

		if (isset($_SERVER[$env]) && is_string($_SERVER[$env]) && $_SERVER[$env] !== '') {
			return $_SERVER[$env];
		}

		return '';
	}

	private static function line(string $value, int $max): string {
		$value = trim(preg_replace('/\s+/', ' ', strip_tags($value)) ?? '');
		if (strlen($value) > $max) {
			return substr($value, 0, $max);
		}

		return $value;
	}
}
