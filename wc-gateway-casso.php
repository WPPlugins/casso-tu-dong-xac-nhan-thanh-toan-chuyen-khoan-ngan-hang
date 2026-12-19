<?php

/**
 * Plugin Name: Casso Flow – Tự động xác nhận thanh toán chuyển khoản ngân hàng
 * Plugin URI: https://casso.vn/plugin-ket-noi-ngan-hang/
 * Description: Casso plugin developed to connect Vietnamese banks with Wordpress. Help automatically confirm the order has been paid by wire transfer in Vietnam.
 * Author: Casso Team
 * Author URI: https://casso.vn/
 * Text Domain: casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang
 * Domain Path: /languages
 * Version: 4.2.3
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * License: GNU General Public License v3.0
 */

if (!defined('ABSPATH')) {
	exit;
}
define('CASSO_VERSION', '4.2.3');
define('CASSO_DIR', plugin_dir_path(__FILE__));
define('CASSO_URL', plugins_url('/', __FILE__));

new CassoPayment();
class CassoPayment
{
	static $webhook_route = "bank_transfer_handler";

	static $default_settings = array(
		'bank_transfer'         =>
		array(
			'case_insensitive' => 'yes',
			'enabled' => 'yes',
			'secure_token' => '',
			'transaction_prefix' => 'DH',
			'acceptable_difference' => 1000,
			'authorization_code' => '',
		),
		// Tài khoản ngân hàng lấy từ Casso: account_name, account_number, bank_name (mã ngân hàng, vd. bidv), bin,
		// connect_status, plan_status, is_show (hiện ở trang thanh toán).
		'bank_transfer_accounts' => array(),
		'order_status' =>
		array(
			'order_status_after_paid'   => 'wc-completed',
			// Không dùng "Đang xử lý": WooCommerce coi đơn đang xử lý là đã thanh toán (mở tải xuống, gửi email...)
			'order_status_after_underpaid' => 'wc-underpaid',
		),
	);
	// Thông tin doanh nghiệp trên Casso, cập nhật mỗi lần liên kết bằng API key.
	static $casso_oauth_settings = array(
		'webhook_id' => 0,
		'user_id' => '',
		'email' => '',
		"business_id" => '',
		"business_name" => ''
	);

	public $domain;
	public $settings;
	public $Admin_Page;

	public function __construct()
	{
		$this->domain = 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang';
		add_action('plugins_loaded', array($this, 'casso_load_plugin_textdomain'));
		add_action('plugins_loaded', array($this, 'load_gateway'), 11);
		add_action('woocommerce_blocks_loaded', array($this, 'woocommerce_casso_woocommerce_blocks_support'));
		add_action('before_woocommerce_init', array($this, 'declare_compatibility'));

		add_action('init', array($this, 'init'));

		$this->settings = self::get_settings();
	}

	public function load_gateway()
	{
		if (!class_exists('WC_Payment_Gateway')) {
			return;
		}
		// Giao diện thanh toán dùng chung với plugin VietQR (mã nguồn gốc: shared/vietqr-ui/ trong repo)
		require_once CASSO_DIR . 'shared/class-payment-box.php';
		\CassoFlow\Shared\Payment_Box::init(array(
			'url'           => CASSO_URL . 'shared/',
			'version'       => CASSO_VERSION,
			'handle'        => 'casso-vietqr',
			'template_path' => 'casso/',
		));
		require_once CASSO_DIR . 'inc/class-casso-api.php';
		require_once CASSO_DIR . 'inc/class-wc-gateway-casso.php';
	}

	public function declare_compatibility()
	{
		if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
		}
	}

	public function init()
	{
		if (class_exists('WooCommerce')) {
			self::maybe_upgrade();
			$this->main();
			// Add "Settings" link when the plugin is active
			add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'casso_add_settings_link'));
			// Đăng kí thêm trạng thái
			add_filter('wc_order_statuses', array($this, 'add_casso_order_statuses'));
			// Đơn "Đã thanh toán" của Casso tính là đã thanh toán (quyền tải file, báo cáo...)
			add_filter('woocommerce_order_is_paid_statuses', array($this, 'add_paid_status'));
			register_post_status('wc-paid', array(
				'label'                     => __('Paid', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'public'                    => true,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: số đơn hàng */
				'label_count'               => _n_noop('Paid (%s)', 'Paid (%s)', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')
			));
			register_post_status('wc-underpaid', array(
				'label'                     =>  __('Underpaid', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'public'                    => true,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: số đơn hàng */
				'label_count'               => _n_noop('Underpaid (%s)', 'Underpaid (%s)', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')
			));
			add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_style'));
			// Trang thanh toán tự kiểm tra đơn đã nhận tiền chưa; "Tôi đã chuyển khoản" yêu cầu Casso đồng bộ ngân hàng ngay
			add_action('wp_ajax_nopriv_casso_order_status', array($this, 'ajax_order_status'));
			add_action('wp_ajax_casso_order_status', array($this, 'ajax_order_status'));
			add_action('wp_ajax_nopriv_casso_check_payment', array($this, 'ajax_check_payment'));
			add_action('wp_ajax_casso_check_payment', array($this, 'ajax_check_payment'));
			// QR ở trang Tài khoản → Xem đơn hàng cho đơn chưa thanh toán
			add_action('woocommerce_view_order', array($this, 'view_order_page'), 5);
		} else {
			// Throw a notice if WooCommerce is NOT active
			add_action('admin_notices', array($this, 'notice_if_not_woocommerce'));
		}
	}

	/**
	 * Dọn cấu hình của bản cũ: mẫu VietQR, bật/tắt QR (nay luôn hiện QR mẫu compact), liên kết OAuth bằng nút bấm
	 * (đã ngừng hoạt động, nay chỉ liên kết bằng API key), API key lưu trùng.
	 */
	public static function maybe_upgrade()
	{
		$settings = get_option('casso');
		if (is_array($settings) && isset($settings['bank_transfer']) && is_array($settings['bank_transfer'])) {
			$legacy = array('viet_qr', 'vietqr_template', 'authorization_code_force_delete', 'webhook', 'title');
			if (array_intersect($legacy, array_keys($settings['bank_transfer']))) {
				foreach ($legacy as $key) {
					unset($settings['bank_transfer'][$key]);
				}
				update_option('casso', $settings);
			}
		}

		$oauth = get_option('casso_oauth');
		if (is_array($oauth) && (isset($oauth['access_token']) || isset($oauth['refresh_token']) || isset($oauth['login_type']))) {
			// Shop đã liên kết bằng nút bấm (OAuth) mà chưa có API key: webhook cũ vẫn chạy, nhắc nhập API key
			if (!empty($oauth['login_type']) && empty($settings['bank_transfer']['authorization_code'])) {
				update_option('casso_needs_api_key', 'yes', false);
			}
			unset($oauth['access_token'], $oauth['refresh_token'], $oauth['expires_at'], $oauth['login_type']);
			update_option('casso_oauth', $oauth);
		}
	}

	public function add_casso_order_statuses($order_statuses)
	{
		$order_statuses['wc-paid'] = __('Paid', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');
		$order_statuses['wc-underpaid'] = __('Underpaid', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang');
		return $order_statuses;
	}

	public function add_paid_status($statuses)
	{
		$statuses[] = 'paid';
		return $statuses;
	}

	public function main()
	{
		if (is_admin()) {
			include(CASSO_DIR . 'inc/class-casso-admin-page.php');
			$this->Admin_Page = new Casso_Admin_Page();
		}
		add_action('woocommerce_api_' . self::$webhook_route, array($this, 'casso_payment_handler'));
		add_filter('woocommerce_payment_gateways', array($this, 'register_gateways'));
	}

	/**
	 * Mỗi ngân hàng có tài khoản đang hiện là một phương thức thanh toán (id casso_up_<mã ngân hàng>).
	 */
	public function register_gateways($gateways)
	{
		if (!class_exists('WC_Gateway_Casso')) {
			return $gateways;
		}
		foreach (self::visible_bank_ids() as $bank_id) {
			$gateways[] = WC_Gateway_Casso::instance($bank_id);
		}
		return $gateways;
	}

	/**
	 * Mã các ngân hàng có tài khoản đang bật hiển thị, rỗng khi tắt plugin.
	 */
	public static function visible_bank_ids()
	{
		$settings = self::get_settings();
		if ('yes' !== $settings['bank_transfer']['enabled']) {
			return array();
		}
		$bank_ids = array();
		foreach (self::accounts_for_bank() as $account) {
			$bank_ids[] = $account['bank_name'];
		}
		return array_values(array_unique($bank_ids));
	}

	/**
	 * Tài khoản đang hiện ở trang thanh toán, của một ngân hàng hoặc tất cả.
	 *
	 * @param string|null $bank_id Mã ngân hàng (vd. bidv), null: mọi ngân hàng.
	 */
	public static function accounts_for_bank($bank_id = null)
	{
		$settings = self::get_settings();
		$accounts = array();
		foreach ((array) $settings['bank_transfer_accounts'] as $account) {
			if (!is_array($account) || empty($account['account_number'])) {
				continue;
			}
			$account['bank_name'] = sanitize_key((string) ($account['bank_name'] ?? ''));
			if ('' === $account['bank_name'] || 'no' === ($account['is_show'] ?? 'yes')) {
				continue;
			}
			if (null === $bank_id || $account['bank_name'] === $bank_id) {
				$accounts[] = $account;
			}
		}
		return $accounts;
	}

	/**
	 * Tên ngân hàng để hiển thị (vd. BIDV) theo mã ngân hàng của Casso và BIN.
	 */
	public static function bank_display_name($bank_id, $bin = '')
	{
		$banks = self::casso_get_list_banks();
		if (isset($banks[$bank_id])) {
			return $banks[$bank_id];
		}
		if ($bin && class_exists('\CassoFlow\Shared\Payment_Box')) {
			$bank = \CassoFlow\Shared\Payment_Box::get_bank($bin);
			if ($bank) {
				return $bank['shortName'] ?? $bank['short_name'] ?? $bank['name'];
			}
		}
		return strtoupper($bank_id);
	}

	/**
	 * Đơn đã nhận đủ tiền: đang ở trạng thái cấu hình "sau khi thanh toán đủ" (hoặc Hoàn thành, Đã thanh toán).
	 * Không dùng $order->is_paid(): đơn thiếu tiền mặc định chuyển sang Đang xử lý, vẫn phải hiện QR và nhận tiền bù.
	 */
	public static function is_order_paid($order)
	{
		$settings = self::get_settings();
		$after_paid = $settings['order_status']['order_status_after_paid'];
		if ('wc-default' === $after_paid) {
			return $order->is_paid() && !$order->has_status(substr($settings['order_status']['order_status_after_underpaid'], 3));
		}
		return $order->has_status(array(substr($after_paid, 3), 'completed', 'paid'));
	}

	public function enqueue_checkout_style()
	{
		if (function_exists('is_checkout') && is_checkout()) {
			wp_enqueue_style('casso-style', CASSO_URL . 'assets/css/style.css', array(), CASSO_VERSION);
		}
	}

	/**
	 * Đơn hàng theo order_id + key (mã đơn trong link trang cảm ơn), chỉ đơn thanh toán qua Casso.
	 */
	private static function order_from_request()
	{
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- xác thực bằng order key, trang cảm ơn có thể bị cache nên không dùng nonce
		$order_id = isset($_REQUEST['order_id']) ? absint($_REQUEST['order_id']) : 0;
		$key = isset($_REQUEST['key']) ? sanitize_text_field(wp_unslash($_REQUEST['key'])) : '';
		// phpcs:enable
		$order = $order_id ? wc_get_order($order_id) : null;
		if (!$order instanceof WC_Order || '' === $key || !hash_equals($order->get_order_key(), $key) || 0 !== strpos($order->get_payment_method(), 'casso_up_')) {
			return null;
		}
		return $order;
	}

	public function ajax_order_status()
	{
		$order = self::order_from_request();
		if (!$order) {
			wp_send_json_error(null, 403);
		}
		nocache_headers();
		wp_send_json(array('paid' => self::is_order_paid($order)));
	}

	public function ajax_check_payment()
	{
		$order = self::order_from_request();
		if (!$order) {
			wp_send_json_error(null, 403);
		}
		// Mỗi đơn chỉ yêu cầu đồng bộ một lần mỗi 20 giây, chỉ khi đơn còn chờ thanh toán
		$lock = 'casso_check_' . $order->get_id();
		if (get_transient($lock) || self::is_order_paid($order) || !$order->has_status(array('pending', 'on-hold', 'underpaid'))) {
			wp_send_json(array('queued' => false));
		}
		set_transient($lock, 1, 20);
		$settings = self::get_settings();
		$bank_id = substr($order->get_payment_method(), strlen('casso_up_'));
		$queued = false;
		foreach (self::accounts_for_bank($bank_id) as $account) {
			// Mỗi tài khoản đồng bộ tối đa một lần mỗi 20 giây cho cả cửa hàng: đơn khách tạo ra không giới hạn,
			// không để ai đó dùng API key của cửa hàng gọi Casso liên tục
			$account_lock = 'casso_sync_' . md5((string) $account['account_number']);
			if (get_transient($account_lock)) {
				$queued = true;
				continue;
			}
			set_transient($account_lock, 1, 20);
			$queued = !is_wp_error(Casso_API::sync($settings['bank_transfer']['authorization_code'], $account['account_number'])) || $queued;
		}
		wp_send_json(array('queued' => $queued));
	}

	public function view_order_page($order_id)
	{
		$order = wc_get_order($order_id);
		if (!$order || 0 !== strpos($order->get_payment_method(), 'casso_up_')) {
			return;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		if (isset($gateways[$order->get_payment_method()])) {
			$gateways[$order->get_payment_method()]->view_order_page($order);
		}
	}

	public function woocommerce_casso_woocommerce_blocks_support()
	{
		if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
			require_once CASSO_DIR . 'inc/class-wc-gateway-casso-blocks-support.php';
			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
					$payment_method_registry->register(new WC_Casso_Blocks_Support());
				}
			);
		}
	}

	public function notice_if_not_woocommerce()
	{
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Casso is not running because WooCommerce is not active. Please activate both plugins.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . '</strong></p></div>';
	}

	static function get_settings()
	{
		$settings = get_option('casso', self::$default_settings);
		$settings = wp_parse_args(is_array($settings) ? $settings : array(), self::$default_settings);
		$settings['bank_transfer'] = wp_parse_args((array) $settings['bank_transfer'], self::$default_settings['bank_transfer']);
		$settings['order_status'] = wp_parse_args((array) $settings['order_status'], self::$default_settings['order_status']);
		return $settings;
	}

	static function casso_oauth_get_settings()
	{
		$settings = get_option('casso_oauth', self::$casso_oauth_settings);
		return wp_parse_args(is_array($settings) ? $settings : array(), self::$casso_oauth_settings);
	}

	static function casso_get_list_banks()
	{
		$banks = array(
			'acb' => 'ACB',
			'bidv' => 'BIDV',
			'mbbank' => 'MB Bank',
			'ocb' => 'OCB',
			'timoplus' => 'Timo Plus',
			'tpbank' => 'TPBank',
			'vietcombank' => 'Vietcombank',
			'vpbank' => 'VPBank',
			'vietinbank' => 'Vietinbank',
			'techcombank' => 'Techcombank',
			'agribank' => 'Agribank',
			'msb' => 'MSB',
			'eximbank' => 'Eximbank',
			'sacombank' => 'Sacombank',
		);
		return $banks;
	}

	static function casso_get_list_bin()
	{
		$banks = array(
			'970416' => 'acb',
			'970418' => 'bidv',
			'970422' => 'mbbank',
			'970448' => 'ocb',
			'970454' => 'timoplus',
			'970423' => 'tpbank',
			'970436' => 'vietcombank',
			'970432' => 'vpbank',
			'970415' => 'vietinbank',
			'970407' => 'techcombank',
			'970405' => 'agribank',
			'970426' => 'msb',
			'970431' => 'eximbank',
			'970403' => 'sacombank',
		);
		return $banks;
	}

	static function casso_connect_status_banks()
	{
		$status = array(
			'0' => __('Inactive', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
			'1' =>  array(
				'0' => __('Active', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'1' => __('Trial', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
				'2' => __('Out of money', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang')
			)
		);
		return $status;
	}

	public function casso_add_settings_link($links)
	{
		$links[] = '<a href="' . esc_url(admin_url('admin.php?page=casso')) . '">' . esc_html__('Settings', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . '</a>';
		$links[] = '<a href="https://casso.vn/plugin-ket-noi-ngan-hang/" target="_blank">' . esc_html__('Docs', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . '</a>';
		return array_reverse($links);
	}

	public function parse_order_id($des)
	{
		$prefix = preg_quote((string) $this->settings['bank_transfer']['transaction_prefix'], '/');
		// case_insensitive = yes: "Bật phân biệt hoa thường"
		$re = '/' . $prefix . '\d+/m' . ('yes' === $this->settings['bank_transfer']['case_insensitive'] ? '' : 'i');
		if (!preg_match($re, (string) $des, $matches)) {
			return null;
		}
		return intval(substr($matches[0], strlen($this->settings['bank_transfer']['transaction_prefix'])));
	}

	//ham de get url
	static function get_webhook_url()
	{
		return WC()->api_request_url(self::$webhook_route);
	}

	static public function generate_random_string($length = 10)
	{
		return wp_generate_password($length, false, false);
	}

	/**
	 * Liên kết Casso bằng API key: đăng ký lại webhook về site này và lấy danh sách tài khoản ngân hàng.
	 *
	 * @return true|WP_Error
	 */
	public static function connect($api_key)
	{
		$settings = self::get_settings();
		if ('' === (string) $settings['bank_transfer']['secure_token']) {
			$settings['bank_transfer']['secure_token'] = self::generate_random_string(16);
		}
		$user_info = Casso_API::user_info($api_key);
		if (is_wp_error($user_info)) {
			return $user_info;
		}
		Casso_API::delete_webhooks($api_key, self::get_webhook_url());
		$webhook = Casso_API::create_webhook($api_key, self::get_webhook_url(), $settings['bank_transfer']['secure_token']);
		if (is_wp_error($webhook)) {
			return $webhook;
		}

		$data = $user_info['data'] ?? array();
		$oauth = self::casso_oauth_get_settings();
		$oauth['webhook_id'] = $webhook['data']['id'] ?? 0;
		$oauth['user_id'] = $data['user']['id'] ?? '';
		$oauth['email'] = $data['user']['email'] ?? '';
		$oauth['business_id'] = $data['business']['id'] ?? '';
		$oauth['business_name'] = $data['business']['name'] ?? '';

		// Giữ lựa chọn ẩn/hiện của tài khoản đã có
		$is_show = array();
		foreach ((array) $settings['bank_transfer_accounts'] as $account) {
			$is_show[($account['bin'] ?? '') . '_' . ($account['account_number'] ?? '')] = $account['is_show'] ?? 'yes';
		}
		$bins = self::casso_get_list_bin();
		$accounts = array();
		foreach ((array) ($data['bankAccs'] ?? array()) as $value) {
			if (1 !== (int) ($value['connectStatus'] ?? 0)) {
				continue;
			}
			$bin = (string) ($value['bank']['bin'] ?? '');
			$bank_id = $bins[$bin] ?? sanitize_key((string) ($value['bank']['codeName'] ?? ''));
			if ('' === $bank_id) {
				continue;
			}
			$account_number = (string) ($value['bankSubAccId'] ?? '');
			$accounts[] = array(
				'account_name'   => (string) ($value['bankAccountName'] ?? ''),
				'account_number' => $account_number,
				'bank_name'      => $bank_id,
				'bin'            => $bin,
				'connect_status' => (int) $value['connectStatus'],
				'plan_status'    => (int) ($value['planStatus'] ?? 0),
				'is_show'        => $is_show[$bin . '_' . $account_number] ?? 'yes',
			);
		}
		$settings['bank_transfer']['authorization_code'] = $api_key;
		$settings['bank_transfer_accounts'] = $accounts;
		update_option('casso', $settings);
		update_option('casso_oauth', $oauth);
		delete_option('casso_needs_api_key');
		return true;
	}

	/**
	 * Huỷ liên kết: xoá webhook trên Casso, xoá API key và danh sách tài khoản.
	 */
	public static function disconnect()
	{
		$settings = self::get_settings();
		if ('' !== (string) $settings['bank_transfer']['authorization_code']) {
			Casso_API::delete_webhooks($settings['bank_transfer']['authorization_code'], self::get_webhook_url());
		}
		$settings['bank_transfer']['authorization_code'] = '';
		$settings['bank_transfer_accounts'] = array();
		update_option('casso', $settings);
		update_option('casso_oauth', self::$casso_oauth_settings);
		delete_option('casso_needs_api_key');
	}

	public function casso_payment_handler()
	{
		$jsonBody = json_decode(file_get_contents('php://input'));
		if (!is_object($jsonBody) || !isset($jsonBody->data)) {
			echo "Missing body";
			die();
		}
		if (!empty($jsonBody->error)) {
			echo "An error occurred";
			die();
		}
		$token = isset($_SERVER['HTTP_SECURE_TOKEN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SECURE_TOKEN'])) : '';
		$secure_token = (string) $this->settings['bank_transfer']['secure_token'];
		if ('' === $secure_token || !hash_equals(strtolower($secure_token), strtolower($token))) {
			echo "Missing secure_token or wrong secure_token";
			die();
		}
		$transactions = is_array($jsonBody->data) ? $jsonBody->data : array($jsonBody->data);
		foreach ($transactions as $transaction) {
			$des = (string) ($transaction->description ?? '');
			$order_id = $this->parse_order_id($des);
			if (is_null($order_id)) {
				echo ("Order ID not found from transaction content: " . esc_html($des) . "\n");
				continue;
			}
			echo ("Start processing orders with transaction code " . esc_html($order_id) . "...\n");
			$order = wc_get_order($order_id);
			// Chỉ đơn thanh toán qua Casso, bằng VND, chưa hoàn tiền: không để khoản chuyển khoản của ai đó
			// đánh dấu đã thanh toán đơn COD, đơn tiền tệ khác (so số tiền sai đơn vị) hay đơn đã hoàn tiền
			if (!$order instanceof WC_Order || 0 !== strpos($order->get_payment_method(), 'casso_up_')
				|| 'VND' !== $order->get_currency() || $order->has_status(array('refunded', 'checkout-draft'))) {
				echo ("Order " . esc_html($order_id) . " is not awaiting a Casso payment\n");
				continue;
			}
			// Casso gửi lại cùng giao dịch (thử lại, gửi lặp): không xử lý lần nữa
			$transaction_id = is_scalar($transaction->id ?? null) ? (string) $transaction->id : '';
			$processed_ids = array_filter((array) $order->get_meta('_casso_transaction_ids', true));
			if ('' !== $transaction_id && in_array($transaction_id, $processed_ids, true)) {
				echo ("Transaction " . esc_html($transaction_id) . " is already processed\n");
				continue;
			}
			if (self::is_order_paid($order)) {
				echo ("Order " . esc_html($order_id) . " is already paid\n");
				continue;
			}
			$money = (float) $order->get_total();
			$paid = (float) ($transaction->amount ?? 0);
			$date_transaction = date_create((string) ($transaction->when ?? ''));
			if ($date_transaction && date_diff(date_create(gmdate('Y-m-d')), $date_transaction)->format('%R%a') < -2) {
				echo esc_html__('Transaction is too old, not processed', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang') . "\n";
				continue;
			}
			/* translators: 1: số tiền, 2: nội dung chuyển khoản, 3: số tài khoản */
			$order_note = sprintf(__('Casso announces received <b>%1$s</b> VND, content <B>%2$s</B> has been moved to <b>Account number %3$s</b>', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'), number_format($paid, 0), esc_html($des), esc_html((string) ($transaction->subAccId ?? '')));
			$order->add_order_note($order_note);
			if ('' !== $transaction_id) {
				$processed_ids[] = $transaction_id;
				$order->update_meta_data('_casso_transaction_ids', array_slice(array_values($processed_ids), -50));
				$order->save();
			}

			$acceptable_difference = abs((int) $this->settings['bank_transfer']['acceptable_difference']);
			if ($paid < $money  - $acceptable_difference) {
				$order->add_order_note(__('The order is underpaid so it is not completed', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
				$status_after_underpaid = $this->settings['order_status']['order_status_after_underpaid'];

				// Chỉ đổi trạng thái đơn còn chờ thanh toán (không kéo đơn đã huỷ, đã xử lý... sang trạng thái khác)
				if ($status_after_underpaid && $status_after_underpaid != "wc-default" && $order->has_status(array('pending', 'on-hold', 'underpaid', 'failed'))) {
					$order->update_status(substr($status_after_underpaid, 3));
				}
			} else {
				$order->payment_complete();
				wc_reduce_stock_levels($order_id);
				$status_after_paid = $this->settings['order_status']['order_status_after_paid'];

				if ($status_after_paid && $status_after_paid != "wc-default") {
					$order->update_status($status_after_paid);
				}
				//NEU THANH TOAN DU THI GHI THEM 1 cai NOTE
				if ($paid > $money + $acceptable_difference) {
					$order->add_order_note(__('Order has been overpaid', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
				}
			}
			echo ("Transaction processing  " . esc_html($order_id) . " success\n");
		}
		die();
	}

	function casso_load_plugin_textdomain()
	{
		load_plugin_textdomain($this->domain, false, dirname(plugin_basename(__FILE__))  . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- nạp bản dịch đóng gói sẵn trong languages/
	}
}
