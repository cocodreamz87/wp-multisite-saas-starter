<?php

declare(strict_types=1);

namespace SaasProvisioner;

if (!defined('ABSPATH')) {
	exit;
}

final class Checkout {
	public function register(): void {
		add_shortcode('saas_pricing', [$this, 'render']);
		add_action('admin_post_nopriv_saas_checkout', [$this, 'start']);
		add_action('admin_post_saas_checkout', [$this, 'start']);
	}

	public function render(): string {
		$plans = Settings::plans();
		$code = $this->query_string('saas_checkout');
		$code = sanitize_key($code);
		$notice = $this->notice($code);

		$html = $this->styles();
		$html .= '<div class="saas-pricing">';

		if ($notice !== '') {
			$tone = $code === 'success' ? 'ok' : 'warn';
			$html .= '<p class="saas-pricing__notice saas-pricing__notice--' . esc_attr($tone) . '" role="status">' . esc_html($notice) . '</p>';
		}

		$html .= '<div class="saas-pricing__intro">';
		$html .= '<p class="saas-pricing__kicker">' . esc_html__('Stripe test mode', 'saas-provisioner') . '</p>';
		$html .= '<h2>' . esc_html__('Pick a plan', 'saas-provisioner') . '</h2>';
		$html .= '<p>' . esc_html__('Pay with a test card. A new site is created when Stripe confirms the subscription.', 'saas-provisioner') . '</p>';
		$html .= '</div>';

		if ($plans === []) {
			$html .= '<p>' . esc_html__('No plans yet. Add one in Network Admin → Tenants.', 'saas-provisioner') . '</p></div>';
			return $html;
		}

		$checked = '';
		foreach ($plans as $plan) {
			if ($plan['price_id'] !== '') {
				$checked = $plan['id'];
				break;
			}
		}

		$html .= '<form class="saas-pricing__form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		$html .= wp_nonce_field('saas_checkout', 'saas_checkout_nonce', true, false);
		$html .= wp_referer_field(false);
		$html .= '<input type="hidden" name="action" value="saas_checkout">';
		$html .= '<div class="saas-pricing__grid">';

		foreach ($plans as $plan) {
			$ready = $plan['price_id'] !== '';
			$id = 'saas-plan-' . $plan['id'];
			$html .= '<label class="saas-plan' . ($ready ? '' : ' saas-plan--disabled') . '" for="' . esc_attr($id) . '">';
			$html .= '<input type="radio" name="plan_id" id="' . esc_attr($id) . '" value="' . esc_attr($plan['id']) . '"';
			if (!$ready) {
				$html .= ' disabled';
			}
			if ($checked === $plan['id']) {
				$html .= ' checked';
			}
			$html .= ' required>';
			$html .= '<span class="saas-plan__name">' . esc_html($plan['name']) . '</span>';
			if ($plan['amount'] !== '') {
				$html .= '<span class="saas-plan__price">' . esc_html($plan['amount']);
				$html .= '<span>/ ' . esc_html($plan['interval']) . '</span></span>';
			}
			if ($plan['blurb'] !== '') {
				$html .= '<span class="saas-plan__blurb">' . esc_html($plan['blurb']) . '</span>';
			}
			if (!$ready) {
				$html .= '<span class="saas-plan__blurb">' . esc_html__('Add a Stripe test price id before this plan can be sold.', 'saas-provisioner') . '</span>';
			}
			$html .= '</label>';
		}

		$html .= '</div>';
		$html .= '<div class="saas-pricing__fields">';
		$html .= $this->field('customer_name', __('Name', 'saas-provisioner'), 'text', 'name');
		$html .= $this->field('customer_email', __('Email', 'saas-provisioner'), 'email', 'email');
		$html .= $this->field('site_title', __('Site title', 'saas-provisioner'), 'text', 'organization');
		$html .= '<button type="submit">' . esc_html__('Continue to checkout', 'saas-provisioner') . '</button>';
		$html .= '</div></form></div>';

		return $html;
	}

	public function start(): void {
		$nonce = sanitize_text_field($this->posted('saas_checkout_nonce'));
		if (!wp_verify_nonce($nonce, 'saas_checkout')) {
			wp_die(esc_html__('Invalid checkout request.', 'saas-provisioner'), '', ['response' => 403]);
		}

		$plan_id = sanitize_key($this->posted('plan_id'));
		$email = sanitize_email($this->posted('customer_email'));
		$name = sanitize_text_field($this->posted('customer_name'));
		$title = sanitize_text_field($this->posted('site_title'));

		if (!is_email($email) || $name === '' || $title === '') {
			$this->back('invalid');
		}

		$plan = Settings::plan($plan_id);
		if ($plan === null || $plan['price_id'] === '') {
			$this->back('unavailable');
		}

		$secret = Settings::secret_key();
		if (!Stripe::is_test_key($secret)) {
			$this->back('error');
		}

		$name = substr($name, 0, 80);
		$title = substr($title, 0, 80);
		$body = Stripe::session_body(
			$plan,
			[
				'email' => $email,
				'name' => $name,
				'site_title' => $title,
			],
			home_url('/?saas_checkout=success'),
			home_url('/?saas_checkout=cancel')
		);

		$response = wp_remote_post(
			'https://api.stripe.com/v1/checkout/sessions',
			[
				'timeout' => 20,
				'headers' => [
					'Authorization' => 'Bearer ' . $secret,
					'Idempotency-Key' => 'saas_' . hash('sha256', strtolower($email) . '|' . $plan['id'] . '|' . $title . '|' . gmdate('YmdHi')),
				],
				'body' => $body,
			]
		);

		if (is_wp_error($response)) {
			error_log('saas-provisioner checkout: ' . $response->get_error_message());
			$this->back('error');
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$data = json_decode((string) wp_remote_retrieve_body($response), true);
		$url = is_array($data) ? (string) ($data['url'] ?? '') : '';

		if ($code < 200 || $code >= 300 || !Stripe::is_checkout_url($url)) {
			$message = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
			if ($message !== '') {
				error_log('saas-provisioner checkout: ' . $message);
			}
			$this->back('error');
		}

		wp_redirect($url);
		exit;
	}

	private function posted(string $key): string {
		if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
			return '';
		}

		return wp_unslash($_POST[$key]);
	}

	private function query_string(string $key): string {
		if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
			return '';
		}

		return wp_unslash($_GET[$key]);
	}

	private function field(string $name, string $label, string $type, string $autocomplete): string {
		$id = 'saas-' . $name;
		return '<label for="' . esc_attr($id) . '">' . esc_html($label)
			. '<input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" type="' . esc_attr($type) . '" autocomplete="' . esc_attr($autocomplete) . '" required maxlength="190">'
			. '</label>';
	}

	private function notice(string $code): string {
		return match ($code) {
			'success' => __('Payment received. Your site is on the way — check your email.', 'saas-provisioner'),
			'cancel' => __('Checkout canceled. No charge was made.', 'saas-provisioner'),
			'error' => __('Checkout could not start. Check the Stripe test key and the price id, then try again.', 'saas-provisioner'),
			'unavailable' => __('That plan is not connected to a Stripe test price yet.', 'saas-provisioner'),
			'invalid' => __('Name, email, and site title are required.', 'saas-provisioner'),
			default => '',
		};
	}

	private function back(string $code): never {
		$target = wp_get_referer();
		if (!is_string($target) || $target === '') {
			$target = home_url('/');
		}
		wp_safe_redirect(add_query_arg('saas_checkout', $code, $target));
		exit;
	}

	private function styles(): string {
		static $done = false;
		if ($done) {
			return '';
		}
		$done = true;

		$path = dirname(__DIR__) . '/assets/pricing.css';
		if (!is_readable($path)) {
			return '';
		}

		$css = (string) file_get_contents($path);
		$css = str_replace('</style', '', $css);

		return '<style>' . $css . '</style>';
	}
}

final class NetworkAdmin {
	public function register(): void {
		add_action('network_admin_menu', [$this, 'menu']);
	}

	public function menu(): void {
		add_menu_page(
			__('Tenants', 'saas-provisioner'),
			__('Tenants', 'saas-provisioner'),
			'manage_network',
			'saas-provisioner',
			[$this, 'render'],
			'dashicons-admin-multisite',
			26
		);
	}

	public function render(): void {
		if (!current_user_can('manage_network')) {
			wp_die(esc_html__('You do not have permission to manage tenants.', 'saas-provisioner'), '', ['response' => 403]);
		}

		if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
			$this->save();
			return;
		}

		$this->page();
	}

	private function save(): void {
		$nonce = isset($_POST['saas_settings_nonce']) && is_string($_POST['saas_settings_nonce'])
			? sanitize_text_field(wp_unslash($_POST['saas_settings_nonce']))
			: '';
		if (!wp_verify_nonce($nonce, 'saas_save_settings')) {
			wp_die(esc_html__('Invalid settings request.', 'saas-provisioner'), '', ['response' => 403]);
		}

		if (!current_user_can('manage_network')) {
			wp_die(esc_html__('You do not have permission to manage tenants.', 'saas-provisioner'), '', ['response' => 403]);
		}

		$current = Settings::all();
		$secret = trim($this->admin_post('secret_key'));
		if ($secret === '') {
			$secret = $current['secret_key'];
		} elseif (!Stripe::is_test_key($secret)) {
			$this->redirect('invalid_key');
		}

		$webhook = trim($this->admin_post('webhook_secret'));
		if ($webhook === '') {
			$webhook = $current['webhook_secret'];
		} elseif (!Stripe::is_webhook_secret($webhook)) {
			$this->redirect('invalid_webhook');
		}

		$theme = Settings::theme_slug($this->admin_post('theme'));
		$names = $this->post_list('plan_name');
		$ids = $this->post_list('plan_id');
		$prices = $this->post_list('plan_price_id');
		$amounts = $this->post_list('plan_amount');
		$intervals = $this->post_list('plan_interval');
		$blurbs = $this->post_list('plan_blurb');

		$plans = [];
		for ($i = 0; $i < 3; $i++) {
			$raw_price = trim($prices[$i] ?? '');
			if ($raw_price !== '' && Settings::price_id($raw_price) === '') {
				$this->redirect('invalid_price');
			}
			$plans[] = [
				'id' => $ids[$i] ?? '',
				'name' => $names[$i] ?? '',
				'price_id' => $raw_price,
				'amount' => $amounts[$i] ?? '',
				'interval' => $intervals[$i] ?? 'month',
				'blurb' => $blurbs[$i] ?? '',
			];
		}

		$clean = Settings::normalize([
			'secret_key' => $secret,
			'webhook_secret' => $webhook,
			'theme' => $theme,
			'plans' => $plans,
		]);

		update_site_option(Settings::OPTION, $clean);
		$this->redirect('saved');
	}

	private function page(): void {
		$settings = Settings::all();
		$plans = $settings['plans'];
		while (count($plans) < 3) {
			$plans[] = [
				'id' => '',
				'name' => '',
				'price_id' => '',
				'amount' => '',
				'interval' => 'month',
				'blurb' => '',
			];
		}

		$notice_code = isset($_GET['saas_notice']) && is_string($_GET['saas_notice'])
			? sanitize_key(wp_unslash($_GET['saas_notice']))
			: '';
		$notice = $this->notice($notice_code);
		$tenants = Tenants::all();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Tenants', 'saas-provisioner') . '</h1>';

		if ($notice !== '') {
			$class = $notice_code === 'saved' ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice) . '</p></div>';
		}

		echo '<p>' . esc_html__('Test mode only. Live Stripe keys are rejected.', 'saas-provisioner') . '</p>';
		echo '<p>' . esc_html__('Webhook URL', 'saas-provisioner') . ': <code>' . esc_html(rest_url('saas/v1/stripe')) . '</code></p>';

		echo '<form method="post">';
		wp_nonce_field('saas_save_settings', 'saas_settings_nonce');
		echo '<h2>' . esc_html__('Stripe', 'saas-provisioner') . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->secret_row(
			'secret_key',
			__('Secret key', 'saas-provisioner'),
			Settings::secret_source(),
			'sk_test_…'
		);
		$this->secret_row(
			'webhook_secret',
			__('Webhook signing secret', 'saas-provisioner'),
			Settings::webhook_source(),
			'whsec_…'
		);
		echo '<tr><th scope="row"><label for="saas-theme">' . esc_html__('Theme', 'saas-provisioner') . '</label></th><td>';
		echo '<input class="regular-text" id="saas-theme" name="theme" value="' . esc_attr($settings['theme']) . '" maxlength="80">';
		echo '<p class="description">' . esc_html__('Stylesheet for every new site. This starter ships one theme: local-service.', 'saas-provisioner') . '</p>';
		echo '</td></tr></tbody></table>';

		echo '<h2>' . esc_html__('Plans', 'saas-provisioner') . '</h2>';
		echo '<p class="description">' . esc_html__('Create a recurring Price in the Stripe test dashboard and paste its price_ id. Empty rows are ignored.', 'saas-provisioner') . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ([__('Name', 'saas-provisioner'), __('Price id', 'saas-provisioner'), __('Amount label', 'saas-provisioner'), __('Interval', 'saas-provisioner'), __('Description', 'saas-provisioner')] as $heading) {
			echo '<th scope="col">' . esc_html($heading) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ($plans as $index => $plan) {
			echo '<tr>';
			echo '<td><input name="plan_name[]" value="' . esc_attr($plan['name']) . '" maxlength="80" class="regular-text">';
			echo '<input type="hidden" name="plan_id[]" value="' . esc_attr($plan['id']) . '"></td>';
			echo '<td><input name="plan_price_id[]" value="' . esc_attr($plan['price_id']) . '" maxlength="80" class="regular-text" placeholder="price_"></td>';
			echo '<td><input name="plan_amount[]" value="' . esc_attr($plan['amount']) . '" maxlength="24" class="small-text" style="width:6rem"></td>';
			echo '<td><select name="plan_interval[]">';
			echo '<option value="month"' . selected($plan['interval'], 'month', false) . '>' . esc_html__('month', 'saas-provisioner') . '</option>';
			echo '<option value="year"' . selected($plan['interval'], 'year', false) . '>' . esc_html__('year', 'saas-provisioner') . '</option>';
			echo '</select></td>';
			echo '<td><input name="plan_blurb[]" value="' . esc_attr($plan['blurb']) . '" maxlength="180" class="large-text"></td>';
			echo '</tr>';
			unset($index);
		}

		echo '</tbody></table>';
		submit_button(__('Save settings', 'saas-provisioner'));
		echo '</form>';

		echo '<h2>' . esc_html__('Sites', 'saas-provisioner') . '</h2>';
		echo '<style>.saas-status{display:inline-block;padding:.1rem .55rem;border-radius:999px;font-size:12px}.saas-status-active{background:#e5f2e6;color:#1d5c28}.saas-status-suspended{background:#f8eadf;color:#8e351c}.saas-status-canceled{background:#eee;color:#444}</style>';

		if ($tenants === []) {
			echo '<p>' . esc_html__('No tenants yet. A row appears after the first paid checkout.', 'saas-provisioner') . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ([__('Site', 'saas-provisioner'), __('Email', 'saas-provisioner'), __('Plan', 'saas-provisioner'), __('Status', 'saas-provisioner'), __('Subscription', 'saas-provisioner'), __('Created (UTC)', 'saas-provisioner')] as $heading) {
				echo '<th scope="col">' . esc_html($heading) . '</th>';
			}
			echo '</tr></thead><tbody>';

			foreach ($tenants as $tenant) {
				$blog_id = (int) ($tenant['blog_id'] ?? 0);
				$url = $blog_id > 0 ? (string) get_site_url($blog_id) : '';
				$status = (string) ($tenant['status'] ?? '');
				if (!in_array($status, [Lifecycle::ACTIVE, Lifecycle::SUSPENDED, Lifecycle::CANCELED], true)) {
					$status = Lifecycle::ACTIVE;
				}

				echo '<tr>';
				echo '<td>';
				if ($url !== '') {
					echo '<a href="' . esc_url($url) . '">' . esc_html($url) . '</a>';
				} else {
					echo esc_html('#' . $blog_id);
				}
				echo '</td>';
				echo '<td>' . esc_html((string) ($tenant['email'] ?? '')) . '</td>';
				echo '<td>' . esc_html((string) ($tenant['plan_id'] ?? '')) . '</td>';
				echo '<td><span class="saas-status saas-status-' . esc_attr($status) . '">' . esc_html($status) . '</span></td>';
				echo '<td><code>' . esc_html((string) ($tenant['subscription_id'] ?? '')) . '</code></td>';
				echo '<td>' . esc_html((string) ($tenant['created_at'] ?? '')) . '</td>';
				echo '</tr>';
			}

			echo '</tbody></table>';
		}

		echo '</div>';
	}

	private function secret_row(string $name, string $label, string $source, string $placeholder): void {
		echo '<tr><th scope="row"><label for="saas-' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>';
		if ($source === 'environment') {
			echo '<p><strong>' . esc_html__('Set from the server environment.', 'saas-provisioner') . '</strong> ';
			echo esc_html__('That value wins over anything saved here.', 'saas-provisioner') . '</p>';
			echo '</td></tr>';
			return;
		}

		echo '<input type="password" class="regular-text" id="saas-' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="" autocomplete="off" placeholder="' . esc_attr($source === 'saved' ? __('Saved — leave blank to keep', 'saas-provisioner') : $placeholder) . '">';
		echo '</td></tr>';
	}

	/**
	 * @return array<int,string>
	 */
	private function post_list(string $key): array {
		if (!isset($_POST[$key]) || !is_array($_POST[$key])) {
			return [];
		}

		$list = [];
		foreach ($_POST[$key] as $value) {
			$list[] = is_string($value) ? wp_unslash($value) : '';
		}

		return $list;
	}

	private function notice(string $code): string {
		return match ($code) {
			'saved' => __('Settings saved.', 'saas-provisioner'),
			'invalid_key' => __('Enter a Stripe test secret key (sk_test_ or rk_test_). Live keys are not accepted.', 'saas-provisioner'),
			'invalid_webhook' => __('Enter a webhook signing secret that starts with whsec_.', 'saas-provisioner'),
			'invalid_price' => __('A price id must look like price_123. Nothing was saved.', 'saas-provisioner'),
			default => '',
		};
	}

	private function admin_post(string $key): string {
		if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
			return '';
		}

		return wp_unslash($_POST[$key]);
	}

	private function redirect(string $notice): never {
		wp_safe_redirect(
			add_query_arg(
				'saas_notice',
				$notice,
				network_admin_url('admin.php?page=saas-provisioner')
			)
		);
		exit;
	}
}
