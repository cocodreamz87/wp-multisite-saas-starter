<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

final class SignatureException extends \RuntimeException {
}

/**
 * Stripe signature checks and Checkout Session payloads. No Stripe SDK.
 */
final class Stripe {
	public static function is_test_key(string $key): bool {
		return preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/', $key) === 1;
	}

	public static function is_webhook_secret(string $secret): bool {
		return preg_match('/^whsec_[A-Za-z0-9]+$/', $secret) === 1 && strlen($secret) <= 200;
	}

	public static function id(string $value, string $prefix): string {
		$value = trim($value);
		$pattern = '/^' . preg_quote($prefix, '/') . '_[A-Za-z0-9]+$/';
		if (preg_match($pattern, $value) !== 1 || strlen($value) > 64) {
			return '';
		}

		return $value;
	}

	/**
	 * Verify a Stripe-Signature header against the raw request body.
	 */
	public static function verify(string $payload, string $header, string $secret, int $tolerance = 300, ?int $now = null): bool {
		if ($secret === '' || $header === '' || $tolerance < 0) {
			return false;
		}

		$timestamp = null;
		$signatures = [];

		foreach (explode(',', $header) as $part) {
			$part = trim($part);
			if (!str_contains($part, '=')) {
				continue;
			}
			[$key, $value] = explode('=', $part, 2);
			$key = trim($key);
			$value = trim($value);
			if ($key === 't' && $timestamp === null) {
				$timestamp = $value;
			} elseif ($key === 'v1' && $value !== '') {
				$signatures[] = $value;
			}
		}

		if ($timestamp === null || $signatures === [] || preg_match('/^[0-9]+$/', $timestamp) !== 1) {
			return false;
		}

		$now ??= time();
		$age = abs($now - (int) $timestamp);
		if ($age > $tolerance) {
			return false;
		}

		$expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
		foreach ($signatures as $signature) {
			if (hash_equals($expected, $signature)) {
				return true;
			}
		}

		return false;
	}

	public static function is_checkout_url(string $url): bool {
		$parts = parse_url($url);
		if (!is_array($parts)) {
			return false;
		}
		if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
			return false;
		}

		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host = strtolower((string) ($parts['host'] ?? ''));

		return $scheme === 'https' && $host === 'checkout.stripe.com';
	}

	/**
	 * Form body for POST /v1/checkout/sessions. http_build_query encodes it the way Stripe expects.
	 *
	 * @param array{id:string,price_id:string} $plan
	 * @param array{email:string,name:string,site_title:string} $customer
	 * @return array<string,mixed>
	 */
	public static function session_body(array $plan, array $customer, string $success_url, string $cancel_url): array {
		return [
			'mode' => 'subscription',
			'success_url' => $success_url,
			'cancel_url' => $cancel_url,
			'customer_email' => $customer['email'],
			'client_reference_id' => $plan['id'],
			'line_items' => [
				[
					'price' => $plan['price_id'],
					'quantity' => 1,
				],
			],
			'metadata' => [
				'plan_id' => $plan['id'],
				'site_title' => $customer['site_title'],
				'customer_name' => $customer['name'],
				'price_id' => $plan['price_id'],
			],
			'subscription_data' => [
				'metadata' => [
					'plan_id' => $plan['id'],
					'site_title' => $customer['site_title'],
				],
			],
		];
	}
}
