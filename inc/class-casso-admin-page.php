<?php

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Trang cài đặt WooCommerce → Casso: liên kết Casso bằng API key, chọn tài khoản nhận tiền, cách xác nhận đơn.
 *
 * @author   Casso Team
 */
class Casso_Admin_Page
{
	const NOTICE_TRANSIENT = 'casso_admin_notice_';

	public function __construct()
	{
		add_action('admin_menu', array($this, 'register_submenu_page'));
		add_action('admin_init', array($this, 'handle_post'));
		add_action('admin_notices', array($this, 'api_key_notice'));
	}

	/**
	 * Register the sub-menu under "WooCommerce"
	 * Link: http://my-site.com/wp-admin/admin.php?page=casso
	 */
	public function register_submenu_page()
	{
		add_submenu_page(
			'woocommerce',
			__('Casso Settings', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
			'Casso',
			'manage_woocommerce',
			'casso',
			array($this, 'admin_page_html')
		);
	}

	/**
	 * Lưu cài đặt; liên kết, cập nhật hoặc huỷ liên kết Casso. Xong thì chuyển về trang cài đặt kèm thông báo.
	 */
	public function handle_post()
	{
		if (!isset($_POST['casso_action'])) {
			return;
		}
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('You do not have permission to change these settings.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
		}
		check_admin_referer('casso_save_settings', 'casso_nonce');

		$action = sanitize_key(wp_unslash($_POST['casso_action']));
		$posted = isset($_POST['settings']) && is_array($_POST['settings']) ? map_deep(wp_unslash($_POST['settings']), 'sanitize_text_field') : array();
		$api_key = isset($_POST['casso_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['casso_api_key']))) : '';
		$notices = array();

		if ('disconnect' === $action) {
			CassoPayment::disconnect();
			$notices[] = array('success', __('Casso has been disconnected.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
		} else {
			$this->save_settings($posted);
			$settings = CassoPayment::get_settings();
			$current_key = (string) $settings['bank_transfer']['authorization_code'];
			// Đổi API key, bấm "Liên kết" hoặc "Cập nhật tài khoản": đăng ký lại webhook, lấy lại danh sách tài khoản
			if ('' !== $api_key && ($api_key !== $current_key || in_array($action, array('connect', 'refresh'), true))) {
				$result = CassoPayment::connect($api_key);
				if (is_wp_error($result) && in_array($result->get_error_data()['status'] ?? 0, array(401, 403), true)) {
					$notices[] = array('error', __('The Casso API key is invalid or has been revoked. Please create a new API key in Casso.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
				} elseif (is_wp_error($result)) {
					/* translators: %s: lỗi từ Casso */
					$notices[] = array('error', sprintf(__('Could not connect to Casso: %s. Please check the API key.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), $result->get_error_message()));
				} else {
					$notices[] = array('success', __('Connected to Casso. Bank accounts and the webhook have been updated.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
				}
			} elseif ('' === $api_key && '' !== $current_key) {
				CassoPayment::disconnect();
				$notices[] = array('success', __('Casso has been disconnected.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
			}
			$notices[] = array('success', __('Settings saved', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
		}

		set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), $notices, MINUTE_IN_SECONDS);
		wp_safe_redirect(admin_url('admin.php?page=casso'));
		exit;
	}

	/**
	 * Lưu các cài đặt chung (không gồm API key và danh sách tài khoản lấy từ Casso).
	 */
	private function save_settings($posted)
	{
		$settings = CassoPayment::get_settings();
		$bank_transfer = $posted['bank_transfer'] ?? array();
		$settings['bank_transfer']['enabled'] = 'yes' === ($bank_transfer['enabled'] ?? 'no') ? 'yes' : 'no';
		$settings['bank_transfer']['case_insensitive'] = 'yes' === ($bank_transfer['case_insensitive'] ?? 'no') ? 'yes' : 'no';
		$prefix = $this->clean_prefix($bank_transfer['transaction_prefix'] ?? '');
		$settings['bank_transfer']['transaction_prefix'] = '' !== $prefix ? $prefix : 'DH';
		$difference = preg_replace('/[^0-9]/', '', (string) ($bank_transfer['acceptable_difference'] ?? ''));
		$settings['bank_transfer']['acceptable_difference'] = '' !== $difference ? (string) (int) $difference : '1000';
		if ('' === (string) $settings['bank_transfer']['secure_token']) {
			$settings['bank_transfer']['secure_token'] = CassoPayment::generate_random_string(16);
		}

		$statuses_paid = $this->casso_get_order_statuses_after_paid();
		$statuses_underpaid = $this->casso_get_order_statuses_after_underpaid();
		$order_status = $posted['order_status'] ?? array();
		if (isset($order_status['order_status_after_paid'], $statuses_paid[$order_status['order_status_after_paid']])) {
			$settings['order_status']['order_status_after_paid'] = $order_status['order_status_after_paid'];
		}
		if (isset($order_status['order_status_after_underpaid'], $statuses_underpaid[$order_status['order_status_after_underpaid']])) {
			$settings['order_status']['order_status_after_underpaid'] = $order_status['order_status_after_underpaid'];
		}

		$is_show = $posted['is_show_account'] ?? array();
		foreach ($settings['bank_transfer_accounts'] as $i => $account) {
			$key = ($account['bin'] ?? '') . '_' . ($account['account_number'] ?? '');
			if (isset($is_show[$key])) {
				$settings['bank_transfer_accounts'][$i]['is_show'] = 'yes' === $is_show[$key] ? 'yes' : 'no';
			}
		}
		update_option('casso', $settings);
	}

	/**
	 * Shop từng liên kết bằng nút bấm (đã ngừng hoạt động) mà chưa có API key.
	 */
	public function api_key_notice()
	{
		if ('yes' !== get_option('casso_needs_api_key') || !current_user_can('manage_woocommerce')) {
			return;
		}
		$settings = CassoPayment::get_settings();
		if ('' !== (string) $settings['bank_transfer']['authorization_code']) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__('Casso: connecting with the "Set up automatic Casso link" button is no longer supported. Orders are still confirmed, but please enter your Casso API key to keep your bank accounts up to date.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')
			. ' <a href="' . esc_url(admin_url('admin.php?page=casso')) . '">' . esc_html__('Enter API key', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . '</a></p></div>';
	}

	/**
	 * Generate the HTML code of the settings page
	 */
	public function admin_page_html()
	{
		if (!current_user_can('manage_woocommerce')) {
			return;
		}
		$settings = CassoPayment::get_settings();
		$info = CassoPayment::casso_oauth_get_settings();
		$api_key = (string) $settings['bank_transfer']['authorization_code'];
		$connected = '' !== $api_key;
		$banks = CassoPayment::casso_get_list_banks();
		$status_labels = CassoPayment::casso_connect_status_banks();
		$notices = get_transient(self::NOTICE_TRANSIENT . get_current_user_id()) ?: array();
		delete_transient(self::NOTICE_TRANSIENT . get_current_user_id());
		$domain_url = 'https://casso.vn/plugin-ket-noi-ngan-hang/';
?>
		<div class="wrap casso-settings">
			<h1><?php esc_html_e('Casso Settings', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></h1>
			<?php foreach ($notices as $notice) : ?>
				<div class="notice notice-<?php echo esc_attr($notice[0]); ?> is-dismissible"><p><?php echo esc_html($notice[1]); ?></p></div>
			<?php endforeach; ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin.php?page=casso')); ?>">
				<?php wp_nonce_field('casso_save_settings', 'casso_nonce'); ?>

				<h2><?php esc_html_e('Connect to Casso', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></h2>
				<p>
					<?php esc_html_e('Casso reads incoming transfers from your bank account and confirms orders automatically. Create an API key in Casso (Integrations → API key) and paste it below.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?>
					<a href="<?php echo esc_url($domain_url); ?>" target="_blank" rel="noopener"><?php esc_html_e('How to get an API key', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></a>
				</p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="casso_api_key"><?php esc_html_e('API key', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></label></th>
							<td>
								<input id="casso_api_key" name="casso_api_key" type="password" class="regular-text code" autocomplete="off" spellcheck="false" value="<?php echo esc_attr($api_key); ?>">
								<?php if ($connected) : ?>
									<button type="submit" name="casso_action" value="refresh" class="button"><?php esc_html_e('Update accounts', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></button>
									<button type="submit" name="casso_action" value="disconnect" class="button button-link-delete" onclick="return confirm('<?php echo esc_js(__('Disconnect Casso? Orders will no longer be confirmed automatically.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')); ?>');"><?php esc_html_e('Disconnect', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></button>
								<?php else : ?>
									<button type="submit" name="casso_action" value="connect" class="button button-primary"><?php esc_html_e('Connect', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></button>
								<?php endif; ?>
								<p class="description">
									<?php if ($connected) : ?>
										<?php
										/* translators: 1: tên doanh nghiệp trên Casso, 2: email */
										printf(esc_html__('Connected to %1$s (%2$s).', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), '<strong>' . esc_html($info['business_name'] ?: '—') . '</strong>', esc_html($info['email'] ?: '—'));
										?>
									<?php else : ?>
										<?php esc_html_e('Not connected.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e('Bank accounts', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></th>
							<td>
								<?php if (empty($settings['bank_transfer_accounts'])) : ?>
									<p class="description"><?php esc_html_e('No bank account yet. Link a bank account in Casso, then click "Update accounts".', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></p>
								<?php else : ?>
									<fieldset>
										<legend class="screen-reader-text"><?php esc_html_e('Bank accounts', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></legend>
										<?php
										foreach ($settings['bank_transfer_accounts'] as $account) :
											$key = ($account['bin'] ?? '') . '_' . ($account['account_number'] ?? '');
											$active = 1 === (int) ($account['connect_status'] ?? 0);
											$status = $active ? ($status_labels[1][(int) ($account['plan_status'] ?? 0)] ?? '') : $status_labels[0];
											?>
											<label style="display: block; margin-bottom: 6px;">
												<input name="settings[is_show_account][<?php echo esc_attr($key); ?>]" type="hidden" value="no">
												<input name="settings[is_show_account][<?php echo esc_attr($key); ?>]" type="checkbox" value="yes" <?php checked('no' !== ($account['is_show'] ?? 'yes')); ?>>
												<strong><?php echo esc_html(CassoPayment::bank_display_name($account['bank_name'] ?? '', $account['bin'] ?? '')); ?></strong>
												· <?php echo esc_html($account['account_number'] ?? ''); ?>
												· <?php echo esc_html(($account['account_name'] ?? '') ?: __('Updating account name', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')); ?>
												<span style="color: <?php echo $active ? '#007017' : '#d63638'; ?>;">(<?php echo esc_html($status); ?>)</span>
											</label>
										<?php endforeach; ?>
										<p class="description"><?php esc_html_e('Checked accounts are offered to customers at checkout, one payment method per bank.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></p>
									</fieldset>
								<?php endif; ?>
							</td>
						</tr>
						<?php if ($connected) : ?>
							<tr>
								<th scope="row"><?php esc_html_e('Webhook URL', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></th>
								<td><code><?php echo esc_html(CassoPayment::get_webhook_url()); ?></code></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>

				<h2><?php esc_html_e('Payment confirmation', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></h2>
				<p><?php esc_html_e('Customers see a VietQR code, buttons to open their banking app and the transfer details. The order is confirmed as soon as Casso receives the transfer.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e('Enable/Disable', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></th>
							<td>
								<label>
									<input name="settings[bank_transfer][enabled]" type="checkbox" value="yes" <?php checked('yes', $settings['bank_transfer']['enabled']); ?>>
									<?php esc_html_e('Turn on bank transfer', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="casso_prefix"><?php esc_html_e('Transaction prefix', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></label></th>
							<td>
								<input id="casso_prefix" name="settings[bank_transfer][transaction_prefix]" type="text" class="small-text" style="width: 10em;" value="<?php echo esc_attr($settings['bank_transfer']['transaction_prefix']); ?>">
								<p class="description"><?php esc_html_e('Maximum 15 characters, no spaces and no special characters. If contained, it will be deleted', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e('Turn on Case Sensitivity', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></th>
							<td>
								<label>
									<input name="settings[bank_transfer][case_insensitive]" type="checkbox" value="yes" <?php checked('yes', $settings['bank_transfer']['case_insensitive']); ?>>
									<?php esc_html_e('Turn on Case Sensitivity', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="casso_difference"><?php esc_html_e('Acceptance difference', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></label></th>
							<td>
								<input id="casso_difference" name="settings[bank_transfer][acceptable_difference]" type="number" min="0" step="1" class="small-text" style="width: 10em;" value="<?php echo esc_attr($settings['bank_transfer']['acceptable_difference']); ?>"> VND
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="order_status_after_paid"><?php esc_html_e('Status after full payment or balance:', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></label></th>
							<td>
								<select name="settings[order_status][order_status_after_paid]" id="order_status_after_paid">
									<?php foreach ($this->casso_get_order_statuses_after_paid() as $key => $value) : ?>
										<option value="<?php echo esc_attr($key); ?>" <?php selected($key, $settings['order_status']['order_status_after_paid']); ?>><?php echo esc_html($value); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="order_status_after_underpaid"><?php esc_html_e('Status if payment is missing:', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></label></th>
							<td>
								<select name="settings[order_status][order_status_after_underpaid]" id="order_status_after_underpaid">
									<?php foreach ($this->casso_get_order_statuses_after_underpaid() as $key => $value) : ?>
										<option value="<?php echo esc_attr($key); ?>" <?php selected($key, $settings['order_status']['order_status_after_underpaid']); ?>><?php echo esc_html($value); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					</tbody>
				</table>

				<p class="submit">
					<button type="submit" name="casso_action" value="save" class="button button-primary"><?php esc_html_e('Save Changes', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'); ?></button>
				</p>
			</form>
			<p>
				<?php
				printf(
					/* translators: 1: link đánh giá, 2: link diễn đàn hỗ trợ */
					wp_kses(__('Wanna get support or give feedback? Please <a href="%1$s">rate Casso</a> or post questions <a href="%2$s">in the forum</a>!', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), array('a' => array('href' => array()))),
					'https://wordpress.org/support/plugin/casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang/reviews/',
					'https://wordpress.org/support/plugin/casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang/'
				);
				?>
			</p>
		</div>
<?php
	}

	public function casso_get_order_statuses_after_paid()
	{
		$statuses = wc_get_order_statuses();
		$statuses['wc-default'] = __('Default', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');
		foreach (array('wc-pending', 'wc-processing', 'wc-on-hold', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-underpaid', 'wc-checkout-draft') as $status) {
			unset($statuses[$status]);
		}
		return $statuses;
	}

	public function casso_get_order_statuses_after_underpaid()
	{
		$statuses = wc_get_order_statuses();
		$statuses['wc-default'] = __('Default', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');
		foreach (array('wc-pending', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-paid', 'wc-checkout-draft') as $status) {
			unset($statuses[$status]);
		}
		return $statuses;
	}

	public function clean_prefix($string)
	{
		$string = str_replace(' ', '', (string) $string);
		if (strlen($string) > 15) {
			$string = substr($string, 0, 15);
		}
		return preg_replace('/[^A-Za-z0-9\-]/', '', $string); // Removes special chars.
	}
}
