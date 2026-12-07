<?php

declare(strict_types=1);

namespace SaasProvisioner\Tests;

use PHPUnit\Framework\TestCase;
use SaasProvisioner\Lifecycle;
use SaasProvisioner\Slug;

final class ProvisioningTest extends TestCase {
	public function test_slug_normalizes_titles(): void {
		self::assertSame('ada-repairs', Slug::make('Ada Repairs'));
		self::assertSame('site', Slug::make('   '));
		self::assertSame('site', Slug::make('你好'));
		self::assertSame(30, strlen(Slug::make(str_repeat('a', 80))));
	}

	public function test_slug_skips_reserved_and_taken_paths(): void {
		self::assertSame('wp-admin-2', Slug::unique('wp-admin', static fn (): bool => false));
		self::assertSame(
			'ada-3',
			Slug::unique('Ada', static fn (string $candidate): bool => $candidate === 'ada' || $candidate === 'ada-2')
		);
	}

	public function test_slug_stops_after_repeated_collisions(): void {
		$slug = Slug::unique('Hello', static fn (): bool => true);
		self::assertSame('hello-' . substr(hash('crc32b', 'hello'), 0, 6), $slug);
	}

	public function test_lifecycle_suspends_restores_and_keeps_cancellations(): void {
		self::assertSame(Lifecycle::SUSPENDED, Lifecycle::next(Lifecycle::ACTIVE, 'suspend'));
		self::assertSame(Lifecycle::CANCELED, Lifecycle::next(Lifecycle::SUSPENDED, 'cancel'));
		self::assertSame(Lifecycle::CANCELED, Lifecycle::next(Lifecycle::CANCELED, 'suspend'));
		self::assertSame(Lifecycle::CANCELED, Lifecycle::next(Lifecycle::CANCELED, 'renew'));
		self::assertSame(Lifecycle::ACTIVE, Lifecycle::next(Lifecycle::SUSPENDED, 'renew'));
		self::assertSame(Lifecycle::ACTIVE, Lifecycle::next(Lifecycle::CANCELED, 'reactivate'));
		self::assertSame(Lifecycle::ACTIVE, Lifecycle::next('nope', 'renew'));
		self::assertSame(Lifecycle::ACTIVE, Lifecycle::next(Lifecycle::ACTIVE, 'unknown'));
	}

	public function test_home_pattern_strips_to_blocks(): void {
		$raw = (string) file_get_contents(dirname(__DIR__) . '/wp-content/themes/local-service/patterns/home.php');
		$content = trim((string) preg_replace('/^<\?php.*?\?>\s*/s', '', $raw));

		self::assertStringStartsWith('<!-- wp:group', $content);
		self::assertStringContainsString('id="contact"', $content);
		self::assertStringNotContainsString('<?php', $content);
	}
}
