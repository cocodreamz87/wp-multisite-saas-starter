<?php

declare(strict_types=1);

namespace SaasProvisioner\Tests;

use PHPUnit\Framework\TestCase;
use SaasProvisioner\Stripe;

final class StripeTest extends TestCase {
	private const SECRET = 'whsec_testsecret';

	public function test_accepts_a_valid_signature(): void {
		$payload = '{"id":"evt_1"}';
		$now = 1_700_000_000;
		$header = saas_sign($payload, self::SECRET, $now);

		self::assertTrue(Stripe::verify($payload, $header, self::SECRET, 300, $now));
	}

	public function test_accepts_whitespace_and_a_second_v1(): void {
		$payload = '{"id":"evt_1"}';
		$now = 1_700_000_000;
		$good = hash_hmac('sha256', $now . '.' . $payload, self::SECRET);
		$header = 't=' . $now . ', v1=deadbeef, v1=' . $good;

		self::assertTrue(Stripe::verify($payload, $header, self::SECRET, 300, $now));
	}

	public function test_rejects_a_tampered_payload(): void {
		$now = 1_700_000_000;
		$header = saas_sign('{"id":"evt_1"}', self::SECRET, $now);

		self::assertFalse(Stripe::verify('{"id":"evt_2"}', $header, self::SECRET, 300, $now));
	}

	public function test_rejects_the_wrong_secret_and_an_expired_timestamp(): void {
		$payload = '{"id":"evt_1"}';
		$now = 1_700_000_000;
		$header = saas_sign($payload, self::SECRET, $now - 301);

		self::assertFalse(Stripe::verify($payload, $header, self::SECRET, 300, $now));
		self::assertFalse(Stripe::verify($payload, saas_sign($payload, self::SECRET, $now), 'whsec_other', 300, $now));
	}

	public function test_rejects_a_missing_header_or_empty_secret(): void {
		self::assertFalse(Stripe::verify('{}', '', self::SECRET, 300, 100));
		self::assertFalse(Stripe::verify('{}', 't=100,v1=abc', '', 300, 100));
	}

	public function test_key_formats(): void {
		self::assertTrue(Stripe::is_test_key('sk_test_abc123'));
		self::assertTrue(Stripe::is_test_key('rk_test_abc123'));
		self::assertFalse(Stripe::is_test_key('sk_live_abc123'));
		self::assertFalse(Stripe::is_test_key('sk_test_'));
		self::assertTrue(Stripe::is_webhook_secret('whsec_abc123'));
		self::assertFalse(Stripe::is_webhook_secret('abc123'));
		self::assertSame('sub_123', Stripe::id('sub_123', 'sub'));
		self::assertSame('', Stripe::id('cus_123', 'sub'));
	}

	public function test_checkout_url_is_locked_to_stripe(): void {
		self::assertTrue(Stripe::is_checkout_url('https://checkout.stripe.com/c/pay/cs_test_123'));
		self::assertFalse(Stripe::is_checkout_url('http://checkout.stripe.com/c/pay/cs_test_123'));
		self::assertFalse(Stripe::is_checkout_url('https://checkout.stripe.com.evil.com/c/pay/cs_test_123'));
		self::assertFalse(Stripe::is_checkout_url('https://user:pass@checkout.stripe.com/c/pay/cs_test_123'));
		self::assertFalse(Stripe::is_checkout_url('https://example.com'));
	}

	public function test_session_body_encodes_for_stripe(): void {
		$body = Stripe::session_body(
			['id' => 'starter', 'price_id' => 'price_123'],
			['email' => 'ada@example.com', 'name' => 'Ada', 'site_title' => 'Ada Repairs'],
			'https://example.com/?saas_checkout=success',
			'https://example.com/?saas_checkout=cancel'
		);

		$encoded = http_build_query($body);

		self::assertSame('subscription', $body['mode']);
		self::assertStringContainsString('line_items%5B0%5D%5Bprice%5D=price_123', $encoded);
		self::assertStringContainsString('metadata%5Bplan_id%5D=starter', $encoded);
		self::assertStringContainsString('metadata%5Bsite_title%5D=Ada+Repairs', $encoded);
		self::assertArrayNotHasKey('secret', $body);
	}
}
