<?php
/**
 * Casso Flow cho WooCommerce Checkout Block: một integration đăng ký mọi phương thức casso_up_<mã ngân hàng>.
 *
 * @package CassoFlow
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use CassoFlow\Shared\Payment_Box;

if (!defined('ABSPATH')) {
	exit;
}

final class WC_Casso_Blocks_Support extends AbstractPaymentMethodType
{
	/**
	 * Tên integration (dữ liệu cho JS nằm ở getSetting('casso_flow_data')), không phải id phương thức thanh toán.
	 *
	 * @var string
	 */
	protected $name = 'casso_flow';

	public function initialize()
	{
		$this->settings = CassoPayment::get_settings();
	}

	public function is_active()
	{
		return !empty($this->get_gateways());
	}

	public function get_payment_method_script_handles()
	{
		$asset_path   = CASSO_DIR . 'assets/js/index.asset.php';
		$asset        = file_exists($asset_path) ? require $asset_path : array();
		wp_register_script(
			'wc-casso-blocks-integration',
			CASSO_URL . 'assets/js/block-support.js',
			$asset['dependencies'] ?? array(),
			$asset['version'] ?? CASSO_VERSION,
			true
		);
		Payment_Box::enqueue_assets();
		wp_enqueue_style('casso-style', CASSO_URL . 'assets/css/style.css', array(), CASSO_VERSION);
		return array('wc-casso-blocks-integration');
	}

	public function get_payment_method_data()
	{
		$methods = array();
		foreach ($this->get_gateways() as $gateway) {
			$methods[] = array(
				'name'        => $gateway->id,
				'title'       => $gateway->get_title(),
				'description' => wp_strip_all_tags(apply_filters('woocommerce_gateway_description', $gateway->description, $gateway->id)), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook của WooCommerce
				'supports'    => array_values(array_filter($gateway->supports, array($gateway, 'supports'))),
			);
		}
		return array(
			'methods'   => $methods,
			'logo_url'  => CASSO_URL . 'assets/casso-logo.svg',
			'power_by'  => __('Automatic transaction checking by Casso Robot', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
			'aria_label' => __('Bank transfer via Casso', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'),
		) + Payment_Box::featured_banks_data();
	}

	/**
	 * @return WC_Gateway_Casso[] Các phương thức Casso đang bật.
	 */
	private function get_gateways()
	{
		$gateways = array();
		foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
			if (0 === strpos($id, 'casso_up_') && 'yes' === $gateway->enabled) {
				$gateways[] = $gateway;
			}
		}
		return $gateways;
	}
}
