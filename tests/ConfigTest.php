<?php

declare(strict_types=1);

namespace SaasProvisioner\Tests;

use PHPUnit\Framework\TestCase;
use SaasProvisioner\Schema;
use SaasProvisioner\Settings;

final class ConfigTest extends TestCase {
	public function test_price_ids_and_theme_slugs(): void {
		self::assertSame('price_123ABC', Settings::price_id(' price_123ABC '));
		self::assertSame('', Settings::price_id('prod_123'));
		self::assertSame('', Settings::price_id('price_'));
		self::assertSame('local-service', Settings::theme_slug('Local Service'));
		self::assertSame('local-service', Settings::theme_slug('../local-service'));
		self::assertSame('local-service', Settings::theme_slug(''));
	}

	public function test_plans_are_normalized(): void {
		$settings = Settings::normalize([
			'secret_key' => 'sk_live_nope',
			'webhook_secret' => 'whsec_ok',
			'theme' => 'Local Service',
			'plans' => [
				['name' => 'Starter', 'price_id' => 'price_starter', 'amount' => '$39', 'blurb' => 'One'],
				['id' => 'starter', 'name' => 'Duplicate', 'price_id' => 'not-a-price'],
				['name' => ''],
			],
		]);

		self::assertSame('', $settings['secret_key']);
		self::assertSame('whsec_ok', $settings['webhook_secret']);
		self::assertSame('local-service', $settings['theme']);
		self::assertCount(2, $settings['plans']);
		self::assertSame('starter', $settings['plans'][0]['id']);
		self::assertSame('price_starter', $settings['plans'][0]['price_id']);
		self::assertSame('starter-2', $settings['plans'][1]['id']);
		self::assertSame('', $settings['plans'][1]['price_id']);
	}

	public function test_schema_names_the_network_tables(): void {
		$sql = Schema::sql('wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci');

		self::assertStringContainsString('CREATE TABLE wp_saas_events', $sql);
		self::assertStringContainsString('CREATE TABLE wp_saas_tenants', $sql);
		self::assertStringContainsString('PRIMARY KEY  (event_id)', $sql);
		self::assertStringContainsString('UNIQUE KEY subscription_id', $sql);
	}

	public function test_schema_rejects_a_bad_prefix(): void {
		$this->expectException(\InvalidArgumentException::class);
		Schema::sql('wp_;drop', '');
	}

	public function test_theme_json_parses(): void {
		$decoded = json_decode(
			(string) file_get_contents(dirname(__DIR__) . '/wp-content/themes/local-service/theme.json'),
			true
		);

		self::assertIsArray($decoded);
		self::assertSame(3, $decoded['version']);
		self::assertFileExists(dirname(__DIR__) . '/wp-content/themes/local-service/templates/index.html');
	}
}
