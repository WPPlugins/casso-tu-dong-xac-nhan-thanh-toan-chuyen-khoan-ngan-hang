<?php
/**
 * Phương thức thanh toán chuyển khoản vào một ngân hàng đã liên kết với Casso (id casso_up_<mã ngân hàng>).
 *
 * @package CassoFlow
 */

if (!defined('ABSPATH')) {
	exit;
}

use CassoFlow\Shared\Payment_Box;

class WC_Gateway_Casso extends WC_Payment_Gateway
{
	public $bank_id;
	public $bank_name;
	public $instructions;
	public $account_details;

	/** @var WC_Gateway_Casso[] */
	private static $instances = array();

	/** @var array Khối thanh toán đã in trên trang trong request này (theme gọi hook trang cảm ơn nhiều lần). */
	private static $rendered = array();

	/**
	 * Mỗi ngân hàng một đối tượng, dù filter woocommerce_payment_gateways chạy nhiều lần.
	 */
	public static function instance($bank_id)
	{
		$bank_id = sanitize_key($bank_id);
		if (!isset(self::$instances[$bank_id])) {
			self::$instances[$bank_id] = new self($bank_id);
		}
		return self::$instances[$bank_id];
	}

	public function __construct($bank_id = '')
	{
		$this->bank_id = sanitize_key($bank_id);
		$this->account_details = CassoPayment::accounts_for_bank($this->bank_id);
		$first = reset($this->account_details);
		$this->bank_name = CassoPayment::bank_display_name($this->bank_id, $first ? $first['bin'] : '');

		$this->id                 = 'casso_up_' . $this->bank_id;
		$this->icon               = apply_filters('woocommerce_icon_' . $this->bank_id, CASSO_URL . 'assets/casso-logo.svg'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook của WooCommerce
		$this->has_fields         = false;
		/* translators: %s: tên ngân hàng */
		$this->method_title       = sprintf(__('Payment via bank %s', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), $this->bank_name);
		$this->method_description = __('Payment by bank transfer. The system automatically confirms the paid order after the transfer is completed.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');

		$this->init_form_fields();
		$this->init_settings();
		// Shop chưa tự đặt tên (đang dùng tên mặc định cũ hoặc mới): bỏ tên đã lưu để WooCommerce dùng tên mặc định,
		// dịch theo ngôn ngữ ở mỗi request. Tên mặc định đồng nhất giữa VietQR, Casso Flow, payOS.
		if (in_array($this->get_option('title'), array('Transfer', 'Chuyển khoản', 'VietQR bank transfer, confirmed instantly', 'Chuyển khoản VietQR vào ngân hàng, xác nhận tức thời'), true)) {
			unset($this->settings['title']);
			update_option($this->get_option_key(), $this->settings, 'yes');
		}
		$this->title        = $this->get_option('title');
		$this->description  = $this->get_option('description');
		$this->instructions = $this->get_option('instructions');

		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
		add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));
		add_action('woocommerce_email_before_order_table', array($this, 'email_instructions'), 10, 3);
	}

	public function init_form_fields()
	{
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __('Enable/Disable', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'type'    => 'checkbox',
				'label'   => __('Enable bank transfer', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'default' => 'yes',
			),
			'title'           => array(
				'title'       => __('Title', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'type'        => 'text',
				'description' => __('This controls the title which the user sees during checkout.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'default'     => __('VietQR bank transfer, confirmed instantly', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __('Description', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'type'        => 'textarea',
				'description' => __('Payment method description that the customer will see on your checkout.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				/* translators: %s: tên ngân hàng */
				'default'     => sprintf(__('Transfer money to our account<b> %s</b>. The order will be confirmed immediately after the transfer', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), $this->bank_name),
				'desc_tip'    => true,
			),
			'instructions'    => array(
				'title'       => __('Instructions', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'type'        => 'textarea',
				'description' => __('Instructions that will be added to the thank you page and emails.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Chỉ dùng cho VND và khi có tài khoản nhận tiền.
	 */
	public function is_available()
	{
		$currencies = apply_filters('casso_supported_currencies', array('VND'));
		return parent::is_available() && !empty($this->account_details) && in_array(get_woocommerce_currency(), $currencies, true);
	}

	public function get_description()
	{
		$des = apply_filters('woocommerce_gateway_description', $this->description, $this->id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook của WooCommerce
		$des .= '<div class="power_by">' . esc_html__('Automatic transaction checking by Casso Robot', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . '</div>';
		return $des . Payment_Box::featured_banks_html();
	}

	/**
	 * Nhiều gateway Casso đang bật (nhiều ngân hàng) và đang dùng tên mặc định: thêm tên ngân hàng để khách phân biệt.
	 */
	public function get_title()
	{
		$title = parent::get_title();
		$default_title = __('VietQR bank transfer, confirmed instantly', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');
		if ($this->title !== $default_title || !function_exists('WC') || !WC()->payment_gateways()) {
			return $title;
		}
		$enabled = 0;
		foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
			if (strpos($id, 'casso_up_') === 0 && 'yes' === $gateway->enabled) {
				$enabled++;
			}
		}
		return $enabled > 1 ? $title . ' (' . $this->bank_name . ')' : $title;
	}

	public function process_payment($order_id)
	{
		$order = wc_get_order($order_id);
		if ($order->get_total() > 0) {
			// Mark as on-hold (we're awaiting the payment).
			$order->update_status(apply_filters('woocommerce_bacs_process_payment_order_status', 'on-hold', $order), __('Awaiting bank transfer', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook của WooCommerce
		} else {
			$order->payment_complete();
		}
		WC()->cart->empty_cart();
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url($order),
		);
	}

	public function thankyou_page($order_id)
	{
		if ($this->instructions) {
			echo wp_kses_post(wpautop(wptexturize($this->instructions)));
		}
		$this->bank_details(wc_get_order($order_id), 'thankyou');
	}

	/**
	 * QR ở trang Tài khoản → Xem đơn hàng, cho đơn chưa thanh toán (khách quay lại trả sau).
	 */
	public function view_order_page($order)
	{
		if ($order->has_status(apply_filters('casso_view_order_statuses', array('on-hold', 'pending'))) && !CassoPayment::is_order_paid($order)) {
			$this->bank_details($order, 'view_order');
		}
	}

	public function email_instructions($order, $sent_to_admin, $plain_text = false)
	{
		if ($sent_to_admin || $this->id !== $order->get_payment_method() || !$order->has_status('on-hold')) {
			return;
		}
		if ($plain_text) {
			if ($this->instructions) {
				echo esc_html(wp_strip_all_tags(wptexturize($this->instructions))) . PHP_EOL . PHP_EOL;
			}
			$this->bank_details($order, 'email_plain');
			return;
		}
		if ($this->instructions) {
			echo wp_kses_post(wpautop(wptexturize($this->instructions)) . PHP_EOL);
		}
		$this->bank_details($order, 'email');
	}

	/**
	 * Mã QR (mẫu compact) và thông tin chuyển khoản; đơn đã thanh toán thì báo đã nhận tiền.
	 *
	 * @param WC_Order $order   Đơn hàng.
	 * @param string   $context thankyou | view_order | email | email_plain.
	 */
	private function bank_details($order, $context)
	{
		if (!$order || empty($this->account_details)) {
			return;
		}
		$is_paid = CassoPayment::is_order_paid($order);
		$is_email = in_array($context, array('email', 'email_plain'), true);
		// Mỗi email đều cần QR; trên trang web chỉ in một lần
		if (!$is_email) {
			$rendered_key = $order->get_id() . ':' . $context;
			if (isset(self::$rendered[$rendered_key])) {
				return;
			}
			self::$rendered[$rendered_key] = true;
		}
		if ($is_paid && $is_email) {
			return;
		}
		$status_check = null;
		if (!$is_paid && !$is_email) {
			$query = array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			);
			$settings = CassoPayment::get_settings();
			$status_check = array(
				'status_url' => add_query_arg($query + array('action' => 'casso_order_status'), admin_url('admin-ajax.php')),
				// Không có API key (shop liên kết bằng cách cũ) thì không đồng bộ ngay được, chỉ chờ webhook
				'check_url'  => '' !== (string) $settings['bank_transfer']['authorization_code'] ? add_query_arg($query + array('action' => 'casso_check_payment'), admin_url('admin-ajax.php')) : '',
			);
		}

		foreach ($this->account_details as $account) {
			Payment_Box::render($context, $order, $this->get_account_fields($order, $account), array(
				'template'     => 'compact',
				'status'       => $is_paid ? 'paid' : 'pending',
				'status_check' => $status_check,
			));
			if ($is_paid) {
				break;
			}
		}
	}

	/**
	 * Thông tin chuyển khoản của đơn hàng vào một tài khoản (filter casso_account_fields).
	 */
	private function get_account_fields($order, $account)
	{
		$settings = CassoPayment::get_settings();
		return apply_filters(
			'casso_account_fields',
			array(
				'bank_name'      => array(
					'label' => __('Bank', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
					'value' => CassoPayment::bank_display_name($account['bank_name'], $account['bin'] ?? ''),
				),
				'bank_id'        => array(
					'label' => 'BIN',
					'value' => (string) ($account['bin'] ?? ''),
				),
				'account_number' => array(
					'label' => __('Account number', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
					'value' => (string) $account['account_number'],
				),
				'account_name'   => array(
					'label' => __('Account name', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
					'value' => (string) ($account['account_name'] ?? ''),
				),
				'amount'         => array(
					'label' => __('Amount', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
					// QR chỉ nhận số nguyên VND.
					'value' => (int) round((float) $order->get_total()),
				),
				'memo'           => array(
					'label' => __('Content', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
					'value' => $settings['bank_transfer']['transaction_prefix'] . $order->get_id(),
				),
			),
			$order,
			$account
		);
	}
}
