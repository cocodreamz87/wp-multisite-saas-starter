<?php

declare(strict_types=1);

namespace SaasProvisioner\Tests;

use PHPUnit\Framework\TestCase;
use SaasProvisioner\MemoryEventStore;
use SaasProvisioner\Order;
use SaasProvisioner\PayloadException;
use SaasProvisioner\Provisioner;
use SaasProvisioner\SignatureException;
use SaasProvisioner\Webhook;

final class WebhookTest extends TestCase {
	private const SECRET = 'whsec_testsecret';
	private const NOW = 1_700_000_000;

	public function test_paid_checkout_provisions_once(): void {
		[$webhook, $store, $provisioner] = $this->handler();
		$payload = $this->session_event();
		$header = saas_sign($payload, self::SECRET, self::NOW);

		$first = $webhook->handle($payload, $header, self::NOW);
		$second = $webhook->handle($payload, $header, self::NOW);

		self::assertFalse($first['duplicate']);
		self::assertTrue($second['duplicate']);
		self::assertCount(1, $provisioner->provisions);
		$order = $provisioner->provisions[0];
		self::assertInstanceOf(Order::class, $order);
		self::assertSame('ada@example.com', $order->email);
		self::assertSame('Ada Repairs', $order->site_title);
		self::assertSame('starter', $order->plan_id);
		self::assertSame('sub_123', $order->subscription_id);
		self::assertSame('cus_123', $order->customer_id);
		self::assertFalse($store->claim('evt_checkout'));
	}

	public function test_expanded_ids_are_read(): void {
		[$webhook, , $provisioner] = $this->handler();
		$payload = $this->session_event([
			'customer' => ['id' => 'cus_expanded'],
			'subscription' => ['id' => 'sub_expanded'],
		]);

		$webhook->handle($payload, saas_sign($payload, self::SECRET, self::NOW), self::NOW);

		self::assertSame('sub_expanded', $provisioner->provisions[0]->subscription_id);
		self::assertSame('cus_expanded', $provisioner->provisions[0]->customer_id);
	}

	public function test_unpaid_or_one_time_checkout_does_not_provision(): void {
		[$webhook, , $provisioner] = $this->handler();

		$unpaid = $this->session_event(['payment_status' => 'unpaid'], 'evt_unpaid');
		$payment = $this->session_event(['mode' => 'payment'], 'evt_payment');
		$webhook->handle($unpaid, saas_sign($unpaid, self::SECRET, self::NOW), self::NOW);
		$webhook->handle($payment, saas_sign($payment, self::SECRET, self::NOW), self::NOW);

		self::assertSame([], $provisioner->provisions);
	}

	public function test_bad_signature_does_not_claim_the_event(): void {
		[$webhook, $store, $provisioner] = $this->handler();
		$payload = $this->session_event();

		$this->expectException(SignatureException::class);
		try {
			$webhook->handle($payload, saas_sign($payload, 'whsec_other', self::NOW), self::NOW);
		} finally {
			self::assertTrue($store->claim('evt_checkout'));
			self::assertSame([], $provisioner->provisions);
		}
	}

	public function test_invalid_json_does_not_block_a_later_event(): void {
		[$webhook, , $provisioner] = $this->handler();
		$broken = '{';

		try {
			$webhook->handle($broken, saas_sign($broken, self::SECRET, self::NOW), self::NOW);
			self::fail('Invalid JSON should be rejected.');
		} catch (PayloadException $exception) {
			self::assertNotSame('', $exception->getMessage());
		}

		$payload = $this->session_event();
		$result = $webhook->handle($payload, saas_sign($payload, self::SECRET, self::NOW), self::NOW);
		self::assertFalse($result['duplicate']);
		self::assertCount(1, $provisioner->provisions);
	}

	public function test_missing_email_releases_the_claim(): void {
		[$webhook, $store] = $this->handler();
		$payload = $this->session_event([
			'customer_details' => ['email' => 'not-an-email', 'name' => 'Ada'],
		]);
		$header = saas_sign($payload, self::SECRET, self::NOW);

		try {
			$webhook->handle($payload, $header, self::NOW);
			self::fail('A checkout without an email should fail.');
		} catch (PayloadException) {
			self::assertTrue($store->claim('evt_checkout'));
		}
	}

	public function test_failed_provision_can_be_retried(): void {
		[$webhook, , $provisioner] = $this->handler();
		$provisioner->fail_next = true;
		$payload = $this->session_event();
		$header = saas_sign($payload, self::SECRET, self::NOW);

		try {
			$webhook->handle($payload, $header, self::NOW);
			self::fail('The first provision should fail.');
		} catch (\RuntimeException $exception) {
			self::assertSame('provision failed', $exception->getMessage());
		}

		$result = $webhook->handle($payload, $header, self::NOW);
		self::assertFalse($result['duplicate']);
		self::assertCount(1, $provisioner->provisions);
	}

	public function test_lifecycle_events_map_to_signals(): void {
		[$webhook, , $provisioner] = $this->handler();

		$events = [
			['customer.subscription.deleted', ['id' => 'sub_123', 'status' => 'canceled'], 'cancel', 'sub_123'],
			['customer.subscription.updated', ['id' => 'sub_123', 'status' => 'past_due'], 'suspend', 'sub_123'],
			['customer.subscription.updated', ['id' => 'sub_123', 'status' => 'unpaid'], 'suspend', 'sub_123'],
			['customer.subscription.updated', ['id' => 'sub_123', 'status' => 'active'], 'reactivate', 'sub_123'],
			['customer.subscription.updated', ['id' => 'sub_123', 'status' => 'incomplete'], null, null],
			['invoice.payment_failed', ['id' => 'in_1', 'subscription' => 'sub_555'], 'suspend', 'sub_555'],
			['invoice.paid', ['id' => 'in_2', 'parent' => ['subscription_details' => ['subscription' => 'sub_777']]], 'renew', 'sub_777'],
			['product.created', ['id' => 'prod_1'], null, null],
		];

		foreach ($events as $index => [$type, $object, $signal, $subscription]) {
			$payload = json_encode([
				'id' => 'evt_' . $index,
				'type' => $type,
				'data' => ['object' => $object],
			], JSON_THROW_ON_ERROR);
			$webhook->handle($payload, saas_sign($payload, self::SECRET, self::NOW), self::NOW);
			if ($signal === null) {
				continue;
			}
			self::assertContains([$signal, $subscription], $provisioner->signals, $type);
		}

		self::assertCount(6, $provisioner->signals);
	}

	/**
	 * @param array<string,mixed> $session
	 * @return array{0:Webhook,1:MemoryEventStore,2:RecordingProvisioner}
	 */
	private function handler(): array {
		$store = new MemoryEventStore();
		$provisioner = new RecordingProvisioner();
		$webhook = new Webhook($store, $provisioner, self::SECRET);

		return [$webhook, $store, $provisioner];
	}

	/**
	 * @param array<string,mixed> $session
	 */
	private function session_event(array $session = [], string $id = 'evt_checkout'): string {
		$object = array_replace([
			'id' => 'cs_test_123',
			'mode' => 'subscription',
			'payment_status' => 'paid',
			'customer' => 'cus_123',
			'subscription' => 'sub_123',
			'customer_details' => [
				'email' => 'ada@example.com',
				'name' => 'Ada',
			],
			'metadata' => [
				'plan_id' => 'starter',
				'site_title' => 'Ada Repairs',
				'customer_name' => 'Ada',
			],
		], $session);

		return json_encode([
			'id' => $id,
			'type' => 'checkout.session.completed',
			'data' => ['object' => $object],
		], JSON_THROW_ON_ERROR);
	}
}

final class RecordingProvisioner implements Provisioner {
	/** @var array<int,Order> */
	public array $provisions = [];

	/** @var array<int,array{0:string,1:string}> */
	public array $signals = [];

	public bool $fail_next = false;

	public function provision(Order $order): int {
		if ($this->fail_next) {
			$this->fail_next = false;
			throw new \RuntimeException('provision failed');
		}
		$this->provisions[] = $order;
		return 42;
	}

	public function apply(string $subscription_id, string $signal): bool {
		$this->signals[] = [$signal, $subscription_id];
		return true;
	}
}
