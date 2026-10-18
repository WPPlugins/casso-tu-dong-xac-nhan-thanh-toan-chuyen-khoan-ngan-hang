<?php
/**
 * Gọi Casso API v2 bằng API key (Casso → Tích hợp → API key).
 *
 * @package CassoFlow
 */

if (!defined('ABSPATH')) {
	exit;
}

class Casso_API
{
	const BASE_URL = 'https://oauth.casso.vn/v2';

	/**
	 * @return array|WP_Error Dữ liệu JSON đã decode khi Casso trả về 2xx.
	 */
	public static function request($method, $path, $api_key, $body = null, $query = array())
	{
		if ('' === (string) $api_key) {
			return new WP_Error('casso_no_api_key', __('Casso API key is missing.', 'casso-tu-dong-xac-nhan-thanh-toan-chuyen-khoan-ngan-hang'));
		}
		$args = array(
			'method'  => $method,
			'timeout' => 10,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Apikey ' . $api_key,
			),
		);
		if (null !== $body) {
			$args['body'] = wp_json_encode($body);
		}
		$response = wp_remote_request(add_query_arg($query, self::BASE_URL . $path), $args);
		if (is_wp_error($response)) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code($response);
		$data = json_decode(wp_remote_retrieve_body($response), true);
		if ($code < 200 || $code >= 300) {
			$message = is_array($data) && !empty($data['desc']) ? $data['desc'] : (is_array($data) && !empty($data['message']) ? $data['message'] : 'HTTP ' . $code);
			return new WP_Error('casso_http_' . $code, $message, array('status' => $code));
		}
		return is_array($data) ? $data : array();
	}

	/**
	 * Doanh nghiệp, người dùng và các tài khoản ngân hàng đã liên kết trên Casso.
	 */
	public static function user_info($api_key)
	{
		return self::request('GET', '/userInfo', $api_key);
	}

	public static function create_webhook($api_key, $webhook_url, $secure_token)
	{
		return self::request('POST', '/webhooks', $api_key, array(
			'webhook'      => $webhook_url,
			'secure_token' => $secure_token,
			'income_only'  => true,
		));
	}

	/**
	 * Xoá mọi webhook trỏ về $webhook_url (trước khi đăng ký lại, hoặc khi huỷ liên kết).
	 */
	public static function delete_webhooks($api_key, $webhook_url)
	{
		return self::request('DELETE', '/webhooks', $api_key, null, array('webhook' => $webhook_url));
	}

	/**
	 * Yêu cầu Casso lấy giao dịch mới từ ngân hàng ngay (khách bấm "Tôi đã chuyển khoản").
	 */
	public static function sync($api_key, $account_number)
	{
		return self::request('POST', '/sync', $api_key, array('bank_acc_id' => $account_number));
	}
}
