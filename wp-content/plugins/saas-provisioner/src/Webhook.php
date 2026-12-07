<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

final class PayloadException extends \RuntimeException {
}

/**
 * Turns a verified Stripe event into a provision, suspend, cancel, or restore.
 */
final class Webhook {
	public function __construct(
		private readonly EventStore $events,
		private readonly Provisioner $provisioner,
		private readonly string $secret,
		private readonly int $tolerance = 300,
	) {
	}

	/**
	 * Public on purpose: Stripe cannot send a WordPress nonce. The signature is the gate.
	 */
	public function register_route(): void {
		register_rest_route(
			'saas/v1',
			'/stripe',
			[
				'methods' => 'POST',
				'callback' => [$this, 'rest'],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function rest(\WP_REST_Request $request): \WP_REST_Response {
		try {
			$result = $this->handle($request->get_body(), $request->get_header('stripe-signature'));
			return new \WP_REST_Response($result, 200);
		} catch (SignatureException $exception) {
			return new \WP_REST_Response(['ok' => false, 'error' => 'invalid_signature'], 400);
		} catch (PayloadException $exception) {
			return new \WP_REST_Response(['ok' => false, 'error' => 'invalid_payload'], 400);
		} catch (\Throwable $exception) {
			error_log('saas-provisioner webhook: ' . $exception->getMessage());
			return new \WP_REST_Response(['ok' => false, 'error' => 'provisioning_failed'], 500);
		}
	}

	/**
	 * @return array{ok:bool,duplicate:bool,type:string}
	 */
	public function handle(string $payload, ?string $header, ?int $now = null): array {
		if (!Stripe::verify($payload, (string) $header, $this->secret, $this->tolerance, $now)) {
			throw new SignatureException('Invalid Stripe signature.');
		}

		$event = json_decode($payload, true);
		if (!is_array($event)) {
			throw new PayloadException('Stripe event is not valid JSON.');
		}

		$id = $event['id'] ?? '';
		if (!is_string($id) || $id === '' || strlen($id) > 191) {
			throw new PayloadException('Stripe event id is missing.');
		}

		$type = isset($event['type']) && is_string($event['type']) ? $event['type'] : '';

		if (!$this->events->claim($id)) {
			return [
				'ok' => true,
				'duplicate' => true,
				'type' => $type,
			];
		}

		try {
			$this->dispatch($event);
		} catch (\Throwable $error) {
			$this->events->release($id);
			throw $error;
		}

		return [
			'ok' => true,
			'duplicate' => false,
			'type' => $type,
		];
	}

	/**
	 * @param array<mixed> $event
	 */
	private function dispatch(array $event): void {
		$type = isset($event['type']) && is_string($event['type']) ? $event['type'] : '';
		$object = $event['data']['object'] ?? null;
		if (!is_array($object)) {
			throw new PayloadException('Stripe event is missing data.object.');
		}

		switch ($type) {
			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
				$this->provision_from_session($object);
				return;
			case 'customer.subscription.deleted':
				$this->provisioner->apply($this->subscription_id($object), 'cancel');
				return;
			case 'customer.subscription.updated':
				$signal = $this->signal_for_status((string) ($object['status'] ?? ''));
				if ($signal !== '') {
					$this->provisioner->apply($this->subscription_id($object), $signal);
				}
				return;
			case 'invoice.payment_failed':
				$this->provisioner->apply($this->subscription_from_invoice($object), 'suspend');
				return;
			case 'invoice.paid':
			case 'invoice.payment_succeeded':
				$this->provisioner->apply($this->subscription_from_invoice($object), 'renew');
				return;
			default:
				return;
		}
	}

	/**
	 * @param array<mixed> $session
	 */
	private function provision_from_session(array $session): void {
		if ((string) ($session['mode'] ?? '') !== 'subscription') {
			return;
		}
		if ((string) ($session['payment_status'] ?? '') === 'unpaid') {
			return;
		}

		$this->provisioner->provision($this->order_from_session($session));
	}

	/**
	 * @param array<mixed> $session
	 */
	private function order_from_session(array $session): Order {
		$details = isset($session['customer_details']) && is_array($session['customer_details']) ? $session['customer_details'] : [];
		$meta = isset($session['metadata']) && is_array($session['metadata']) ? $session['metadata'] : [];

		$email = '';
		if (isset($details['email']) && is_string($details['email'])) {
			$email = $details['email'];
		} elseif (isset($session['customer_email']) && is_string($session['customer_email'])) {
			$email = $session['customer_email'];
		}
		$email = strtolower(trim($email));
		if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			throw new PayloadException('Checkout session is missing a valid email.');
		}

		$name = '';
		if (isset($meta['customer_name']) && is_string($meta['customer_name'])) {
			$name = $meta['customer_name'];
		} elseif (isset($details['name']) && is_string($details['name'])) {
			$name = $details['name'];
		}
		$name = $this->line($name, 80);
		if ($name === '') {
			$local = strstr($email, '@', true);
			$name = is_string($local) && $local !== '' ? $local : 'there';
		}

		$title = isset($meta['site_title']) && is_string($meta['site_title']) ? $this->line($meta['site_title'], 80) : '';
		if ($title === '') {
			$title = $this->line($name . ' site', 80);
		}

		$plan_id = isset($meta['plan_id']) && is_string($meta['plan_id']) ? strtolower($meta['plan_id']) : '';
		$plan_id = preg_replace('/[^a-z0-9_-]/', '', $plan_id) ?? '';
		$plan_id = substr(trim($plan_id, '-_'), 0, 64);

		$subscription_id = Stripe::id($this->string_id($session['subscription'] ?? ''), 'sub');
		if ($subscription_id === '') {
			throw new PayloadException('Checkout session is missing a subscription id.');
		}

		return new Order(
			email: $email,
			name: $name,
			site_title: $title,
			plan_id: $plan_id,
			customer_id: Stripe::id($this->string_id($session['customer'] ?? ''), 'cus'),
			subscription_id: $subscription_id,
		);
	}

	/**
	 * @param array<mixed> $object
	 */
	private function subscription_id(array $object): string {
		$id = isset($object['id']) && is_string($object['id']) ? $object['id'] : '';
		return Stripe::id($id, 'sub');
	}

	/**
	 * @param array<mixed> $invoice
	 */
	private function subscription_from_invoice(array $invoice): string {
		$direct = Stripe::id($this->string_id($invoice['subscription'] ?? ''), 'sub');
		if ($direct !== '') {
			return $direct;
		}

		$parent = $invoice['parent']['subscription_details']['subscription'] ?? '';
		return Stripe::id($this->string_id($parent), 'sub');
	}

	private function signal_for_status(string $status): string {
		return match ($status) {
			'past_due', 'unpaid' => 'suspend',
			'canceled', 'incomplete_expired' => 'cancel',
			'active', 'trialing' => 'reactivate',
			default => '',
		};
	}

	private function string_id(mixed $value): string {
		if (is_string($value)) {
			return $value;
		}
		if (is_array($value) && isset($value['id']) && is_string($value['id'])) {
			return $value['id'];
		}

		return '';
	}

	private function line(string $value, int $max): string {
		$value = trim(preg_replace('/\s+/', ' ', strip_tags($value)) ?? '');
		if (strlen($value) > $max) {
			return substr($value, 0, $max);
		}

		return $value;
	}
}
