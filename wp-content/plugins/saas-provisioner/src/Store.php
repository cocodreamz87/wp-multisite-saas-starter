<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

interface EventStore {
	public function claim(string $event_id): bool;

	public function release(string $event_id): void;
}

final class MemoryEventStore implements EventStore {
	/** @var array<string,true> */
	private array $ids = [];

	public function claim(string $event_id): bool {
		if ($event_id === '' || isset($this->ids[$event_id])) {
			return false;
		}
		$this->ids[$event_id] = true;
		return true;
	}

	public function release(string $event_id): void {
		unset($this->ids[$event_id]);
	}
}

final class Schema {
	public static function table(string $suffix): string {
		if (!in_array($suffix, ['saas_events', 'saas_tenants'], true)) {
			throw new \InvalidArgumentException('Unknown table.');
		}

		global $wpdb;
		$prefix = 'wp_';
		if (isset($wpdb) && is_object($wpdb) && is_string($wpdb->base_prefix ?? null) && preg_match('/^[A-Za-z0-9_]+$/', $wpdb->base_prefix) === 1) {
			$prefix = $wpdb->base_prefix;
		}

		return $prefix . $suffix;
	}

	public static function sql(string $prefix, string $charset): string {
		if (preg_match('/^[A-Za-z0-9_]+$/', $prefix) !== 1) {
			throw new \InvalidArgumentException('Invalid table prefix.');
		}
		if (preg_match('/^[A-Za-z0-9_ ]*$/', $charset) !== 1) {
			throw new \InvalidArgumentException('Invalid charset clause.');
		}

		$events = $prefix . 'saas_events';
		$tenants = $prefix . 'saas_tenants';

		return "CREATE TABLE {$events} (
  event_id varchar(191) NOT NULL,
  processed_at datetime NOT NULL,
  PRIMARY KEY  (event_id)
) {$charset};
CREATE TABLE {$tenants} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint(20) unsigned NOT NULL,
  subscription_id varchar(64) NOT NULL DEFAULT '',
  customer_id varchar(64) NOT NULL DEFAULT '',
  plan_id varchar(64) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY subscription_id (subscription_id),
  KEY blog_id (blog_id)
) {$charset};";
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = '';
		if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_charset_collate')) {
			$charset = (string) $wpdb->get_charset_collate();
		}
		$prefix = 'wp_';
		if (isset($wpdb) && is_object($wpdb) && is_string($wpdb->base_prefix ?? null)) {
			$prefix = $wpdb->base_prefix;
		}

		dbDelta(self::sql($prefix, $charset));
		update_site_option('saas_provisioner_db', '1');
	}

	public static function install_if_needed(): void {
		if (get_site_option('saas_provisioner_db') === '1') {
			return;
		}
		self::install();
	}
}

final class WpdbEventStore implements EventStore {
	public function claim(string $event_id): bool {
		global $wpdb;

		$table = Schema::table('saas_events');
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (event_id, processed_at) VALUES (%s, %s)",
				$event_id,
				gmdate('Y-m-d H:i:s')
			)
		);

		if ($result === false) {
			throw new \RuntimeException('Could not store the Stripe event id.');
		}

		return (int) $wpdb->rows_affected === 1;
	}

	public function release(string $event_id): void {
		global $wpdb;

		$wpdb->delete(Schema::table('saas_events'), ['event_id' => $event_id], ['%s']);
	}
}

final class Tenants {
	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_by_subscription(string $subscription_id): ?array {
		global $wpdb;

		if ($subscription_id === '') {
			return null;
		}

		$table = Schema::table('saas_tenants');
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, blog_id, subscription_id, customer_id, plan_id, email, status FROM {$table} WHERE subscription_id = %s LIMIT 1",
				$subscription_id
			),
			ARRAY_A
		);

		return is_array($row) ? $row : null;
	}

	/**
	 * @param array{blog_id:int,subscription_id:string,customer_id:string,plan_id:string,email:string} $row
	 */
	public static function insert(array $row): void {
		global $wpdb;

		$now = gmdate('Y-m-d H:i:s');
		$inserted = $wpdb->insert(
			Schema::table('saas_tenants'),
			[
				'blog_id' => $row['blog_id'],
				'subscription_id' => $row['subscription_id'],
				'customer_id' => $row['customer_id'],
				'plan_id' => $row['plan_id'],
				'email' => $row['email'],
				'status' => Lifecycle::ACTIVE,
				'created_at' => $now,
				'updated_at' => $now,
			],
			['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
		);

		if ($inserted === false) {
			throw new \RuntimeException('Could not store the tenant.');
		}
	}

	public static function set_status(int $id, string $status): void {
		if (!in_array($status, [Lifecycle::ACTIVE, Lifecycle::SUSPENDED, Lifecycle::CANCELED], true)) {
			throw new \InvalidArgumentException('Unknown tenant status.');
		}

		global $wpdb;

		$wpdb->update(
			Schema::table('saas_tenants'),
			[
				'status' => $status,
				'updated_at' => gmdate('Y-m-d H:i:s'),
			],
			['id' => $id],
			['%s', '%s'],
			['%d']
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function all(): array {
		global $wpdb;

		$table = Schema::table('saas_tenants');
		$rows = $wpdb->get_results(
			"SELECT id, blog_id, subscription_id, plan_id, email, status, created_at FROM {$table} ORDER BY id DESC LIMIT 100",
			ARRAY_A
		);

		return is_array($rows) ? $rows : [];
	}
}
