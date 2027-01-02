<?php
/**
 * Ultimate Multisite Domains: domain selling capability.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Providers/Ultimate_Multisite_Domains
 * @since n.e.x.t
 */

namespace WP_Ultimo\Integrations\Providers\Ultimate_Multisite_Domains;

use WP_Ultimo\Integrations\Base_Capability_Module;
use WP_Ultimo\Integrations\Capabilities\Domain_Selling_Capability;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Sells domains through the UltimateMultisite.com registration service.
 *
 * Prices returned here are what the service charges the network's account.
 * The retail price the customer pays is set by the network admin.
 *
 * @since n.e.x.t
 */
class Ultimate_Multisite_Domains_Domain_Selling extends Base_Capability_Module implements Domain_Selling_Capability {

	/**
	 * Site transient that caches the price list.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const PRICE_LIST_TRANSIENT = 'wu_domain_registration_tlds';

	/**
	 * Features supported by this module.
	 *
	 * @since n.e.x.t
	 * @var array
	 */
	protected array $supported_features = ['domain-registration'];

	/**
	 * {@inheritdoc}
	 */
	public function get_capability_id() {

		return self::ID;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title() {

		return __('Domain Selling', 'ultimate-multisite');
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_explainer_lines() {

		return [
			'will'     => [
				__('Search for domains and check availability and price in real time.', 'ultimate-multisite'),
				__('Register domains for your customers and charge the cost to your UltimateMultisite.com account.', 'ultimate-multisite'),
				__('Manage DNS records, renewal, registrar lock and WHOIS privacy for those domains.', 'ultimate-multisite'),
			],
			'will_not' => [
				__('Register premium domains or transfer in domains registered elsewhere.', 'ultimate-multisite'),
				__('Change nameservers. Domains registered here use the nameservers of the service.', 'ultimate-multisite'),
			],
		];
	}

	/**
	 * Returns the service client of the parent integration.
	 *
	 * @since n.e.x.t
	 * @return \WP_Ultimo\Domain_Registration\Domain_Registration_Client
	 */
	protected function client() {

		return $this->get_integration()->get_client();
	}

	/**
	 * Builds an error result in the shape the selling engine expects.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error|string $error The error.
	 * @return array
	 */
	protected function error($error) {

		if (is_wp_error($error)) {
			wu_log_add('domain-registration', $error->get_error_code() . ': ' . $error->get_error_message(), 'error');

			return [
				'success'    => false,
				'message'    => $error->get_error_message(),
				'error_code' => $error->get_error_code(),
			];
		}

		return [
			'success' => false,
			'message' => (string) $error,
		];
	}

	/**
	 * Builds a success result in the shape the selling engine expects.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $message Message.
	 * @param array  $data    Result data.
	 * @return array
	 */
	protected function success($message, array $data = []) {

		return array_merge(
			[
				'success' => true,
				'message' => $message,
			],
			$data,
			['data' => $data]
		);
	}

	/**
	 * Normalizes a domain name.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Domain name or URL.
	 * @return string
	 */
	protected function normalize_domain($domain) {

		$domain = strtolower(trim((string) $domain));
		$domain = (string) preg_replace('#^https?://#', '', $domain);
		$domain = (string) preg_replace('#/.*$#', '', $domain);

		return trim($domain, '.');
	}

	/**
	 * Builds the key that identifies one purchase across retries.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $action Purchase type.
	 * @param string $domain Full domain name.
	 * @param string $detail Anything else that distinguishes the purchase.
	 * @return string
	 */
	protected function idempotency_key($action, $domain, $detail) {

		return hash('sha256', implode('|', [network_home_url(), $action, $domain, $detail]));
	}

	/**
	 * Returns the price list of the service, keyed by extension.
	 *
	 * @since n.e.x.t
	 *
	 * @param bool $refresh Whether to bypass the cache.
	 * @return array<string, array>|\WP_Error
	 */
	public function get_price_list($refresh = false) {

		$list = $refresh ? false : get_site_transient(self::PRICE_LIST_TRANSIENT);

		if (is_array($list)) {
			return $list;
		}

		$response = $this->client()->get_tlds();

		if (is_wp_error($response)) {
			return $response;
		}

		$list = [];

		foreach ((array) ($response['tlds'] ?? []) as $item) {
			$tld = strtolower(ltrim((string) ($item['tld'] ?? ''), '.'));

			if ('' === $tld || ! isset($item['registration_price'])) {
				continue;
			}

			$list[ $tld ] = [
				'registration_price' => (float) $item['registration_price'],
				'renewal_price'      => (float) ($item['renewal_price'] ?? $item['registration_price']),
				'currency'           => strtoupper((string) ($item['currency'] ?? 'USD')),
			];
		}

		if ($list) {
			set_site_transient(self::PRICE_LIST_TRANSIENT, $list, 12 * HOUR_IN_SECONDS);
		}

		return $list;
	}

	/**
	 * Returns the extensions the service sells.
	 *
	 * @since n.e.x.t
	 * @return array<string>
	 */
	public function get_supported_tlds() {

		$list = $this->get_price_list();

		return is_wp_error($list) ? [] : array_keys($list);
	}

	/**
	 * Refreshes and returns the extensions the service sells.
	 *
	 * @since n.e.x.t
	 * @return array<string>
	 */
	public function sync_tlds() {

		$list = $this->get_price_list(true);

		return is_wp_error($list) ? [] : array_keys($list);
	}

	/**
	 * Returns what the service charges for an extension.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $tld   Extension.
	 * @param int    $years Number of years.
	 * @return array
	 */
	public function get_domain_pricing(string $tld, int $years = 1): array {

		$tld   = strtolower(ltrim($tld, '.'));
		$years = max(1, min(10, $years));
		$list  = $this->get_price_list();

		if (is_wp_error($list)) {
			return $this->error($list);
		}

		if ( ! isset($list[ $tld ])) {
			return $this->error(__('This extension is not available through Ultimate Multisite Domains.', 'ultimate-multisite'));
		}

		$total = $list[ $tld ]['registration_price'] + ($years - 1) * $list[ $tld ]['renewal_price'];

		return [
			'success' => true,
			'price'   => $total,
			'data'    => [
				'tld'               => $tld,
				'years'             => $years,
				'base_price'        => $total,
				'currency'          => $list[ $tld ]['currency'],
				'registration_cost' => $list[ $tld ]['registration_price'],
				'renewal_cost'      => $list[ $tld ]['renewal_price'],
			],
		];
	}

	/**
	 * Returns the base price for an extension, or 0 when unknown.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $tld   Extension.
	 * @param int    $years Number of years.
	 * @return float
	 */
	public function get_base_price(string $tld, int $years = 1): float {

		$pricing = $this->get_domain_pricing($tld, $years);

		return empty($pricing['success']) ? 0.0 : (float) $pricing['price'];
	}

	/**
	 * Searches for domains that can be registered.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Name or full domain to search for.
	 * @param array  $tlds        Extensions to check. Empty lets the service choose.
	 * @return array
	 */
	public function search_domains(string $domain_name, array $tlds = []): array {

		$domain_name = strtolower(trim($domain_name));

		if ('' === $domain_name) {
			return $this->error(__('Domain name is required.', 'ultimate-multisite'));
		}

		$response = $this->client()->search_domains($domain_name, $tlds);

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		$results = [];

		foreach ((array) ($response['results'] ?? []) as $item) {
			$domain = $this->normalize_domain($item['domain'] ?? '');

			if ('' === $domain) {
				continue;
			}

			$parts = explode('.', $domain);

			$results[] = [
				'domain'        => $domain,
				'tld'           => (string) ($item['tld'] ?? end($parts)),
				'available'     => ! empty($item['available']) && empty($item['premium']),
				'price'         => (float) ($item['price'] ?? 0),
				'renewal_price' => (float) ($item['renewal_price'] ?? ($item['price'] ?? 0)),
				'currency'      => strtoupper((string) ($item['currency'] ?? 'USD')),
				'premium'       => ! empty($item['premium']),
				'reason'        => (string) ($item['reason'] ?? ''),
			];
		}

		if ( ! $results) {
			return $this->error(__('No domain search results returned.', 'ultimate-multisite'));
		}

		return [
			'success' => true,
			'data'    => [
				'results'       => $results,
				'searched_term' => $domain_name,
				'provider'      => $this->get_integration()->get_id(),
			],
		];
	}

	/**
	 * Reads a registrant field that providers name in different ways.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $data Registrant data.
	 * @param array $keys Keys to try, in order.
	 * @return string
	 */
	protected function pick(array $data, array $keys) {

		foreach ($keys as $key) {
			if (isset($data[ $key ]) && '' !== (string) $data[ $key ]) {
				return trim((string) $data[ $key ]);
			}
		}

		return '';
	}

	/**
	 * Registers a domain and pays for it from the account balance.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name     Full domain name.
	 * @param array  $registrant_info Registrant contact details. Also accepts auto_renew and max_price.
	 * @param int    $years           Number of years.
	 * @return array
	 */
	public function register_domain(string $domain_name, array $registrant_info, int $years = 1): array {

		$domain_name = $this->normalize_domain($domain_name);
		$years       = max(1, min(10, $years));

		if ('' === $domain_name || ! str_contains($domain_name, '.')) {
			return $this->error(__('Invalid domain name format.', 'ultimate-multisite'));
		}

		$auto_renew = isset($registrant_info['auto_renew'])
			? (bool) $registrant_info['auto_renew']
			: (bool) wu_get_setting('domain_seller_auto_renew_default', true);

		$payload = [
			'domain'     => $domain_name,
			'years'      => $years,
			'auto_renew' => $auto_renew,
			'site_url'   => network_home_url(),
			'registrant' => [
				'first_name'   => $this->pick($registrant_info, ['first_name', 'FirstName']),
				'last_name'    => $this->pick($registrant_info, ['last_name', 'LastName']),
				'organization' => $this->pick($registrant_info, ['organization', 'OrganizationName', 'company', 'Company']),
				'email'        => $this->pick($registrant_info, ['email', 'EmailAddress', 'Email']),
				'phone'        => $this->pick($registrant_info, ['phone', 'Phone']),
				'address1'     => $this->pick($registrant_info, ['address1', 'Address1', 'address', 'Address']),
				'address2'     => $this->pick($registrant_info, ['address2', 'Address2']),
				'city'         => $this->pick($registrant_info, ['city', 'City']),
				'state'        => $this->pick($registrant_info, ['state', 'StateProvince', 'State']),
				'postal_code'  => $this->pick($registrant_info, ['postal_code', 'PostalCode', 'zip', 'Zip']),
				'country'      => $this->pick($registrant_info, ['country', 'Country']),
			],
		];

		// The most the network agreed to pay. The service refuses the purchase when its price is higher.
		if (isset($registrant_info['max_price']) && is_numeric($registrant_info['max_price'])) {
			$payload['max_price'] = (float) $registrant_info['max_price'];
		}

		$response = $this->client()->register_domain($payload, $this->idempotency_key('register', $domain_name, (string) $years));

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		$status  = (string) ($response['status'] ?? 'pending');
		$charged = isset($response['charged']) && is_array($response['charged']) ? $response['charged'] : [];

		$data = [
			'domain'          => $domain_name,
			'years'           => $years,
			'status'          => 'active' === $status ? 'active' : 'registration_pending',
			'expiry_date'     => (string) ($response['expires_at'] ?? ''),
			'auto_renew'      => (bool) ($response['auto_renew'] ?? $auto_renew),
			'whois_privacy'   => ! empty($response['privacy']),
			'order_id'        => (string) ($charged['order_id'] ?? ''),
			'transaction_id'  => (string) ($response['operation_id'] ?? ''),
			'action_required' => 'action_required' === $status,
			'charged_amount'  => (float) ($charged['amount'] ?? 0),
			'wholesale_price' => (float) ($charged['amount'] ?? 0),
			'currency'        => strtoupper((string) ($charged['currency'] ?? 'USD')),
		];

		$message = 'active' === $status
			? __('Domain registration completed successfully.', 'ultimate-multisite')
			: __('Domain registration was accepted and is still being processed.', 'ultimate-multisite');

		return $this->success($message, $data);
	}

	/**
	 * Pays for the renewal of a domain from the account balance.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param int    $years       Number of years.
	 * @return array
	 */
	public function renew_domain(string $domain_name, int $years = 1): array {

		$domain_name = $this->normalize_domain($domain_name);
		$years       = max(1, min(10, $years));

		// One paid renewal per domain and day, however often the request is repeated.
		$response = $this->client()->renew_registration($domain_name, $years, $this->idempotency_key('renew', $domain_name, $years . '|' . gmdate('Y-m-d')));

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		$charged = isset($response['charged']) && is_array($response['charged']) ? $response['charged'] : [];

		return $this->success(
			__('Domain renewal paid.', 'ultimate-multisite'),
			[
				'domain'         => $domain_name,
				'years'          => $years,
				'expiry_date'    => (string) ($response['expires_at'] ?? ''),
				'charged_amount' => (float) ($charged['amount'] ?? 0),
				'currency'       => strtoupper((string) ($charged['currency'] ?? 'USD')),
			]
		);
	}

	/**
	 * Returns the status and settings of a registered domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function get_domain_info(string $domain_name): array {

		$domain_name = $this->normalize_domain($domain_name);
		$response    = $this->client()->get_registration($domain_name);

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		return [
			'success' => true,
			'message' => __('Domain information retrieved successfully.', 'ultimate-multisite'),
			'data'    => [
				'domain'      => $domain_name,
				'status'      => (string) ($response['status'] ?? ''),
				'expires'     => (string) ($response['expires_at'] ?? ''),
				'created_at'  => (string) ($response['created_at'] ?? ''),
				'locked'      => ! empty($response['locked']),
				'private'     => ! empty($response['privacy']),
				'auto_renew'  => ! empty($response['auto_renew']),
				'nameservers' => array_values((array) ($response['nameservers'] ?? [])),
			],
		];
	}

	/**
	 * Changes one setting of a registration.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param array  $changes     Settings to change.
	 * @param string $message     Success message.
	 * @return array
	 */
	protected function update_setting($domain_name, array $changes, $message) {

		$domain_name = $this->normalize_domain($domain_name);
		$response    = $this->client()->update_registration($domain_name, $changes);

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		return $this->success($message, array_merge(['domain' => $domain_name], $changes));
	}

	/**
	 * Nameservers cannot be changed. The service hosts the DNS of its domains.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param array  $nameservers Nameservers. Not used.
	 * @return array
	 */
	public function update_nameservers(string $domain_name, array $nameservers): array {

		return $this->error(__('Domains registered through Ultimate Multisite Domains use the nameservers of the service. Manage the DNS records instead.', 'ultimate-multisite'));
	}

	/**
	 * Locks a domain against transfers.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function enable_domain_lock(string $domain_name): array {

		return $this->update_setting($domain_name, ['locked' => true], __('Domain locked successfully.', 'ultimate-multisite'));
	}

	/**
	 * Unlocks a domain so it can be transferred.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function disable_domain_lock(string $domain_name): array {

		return $this->update_setting($domain_name, ['locked' => false], __('Domain unlocked successfully.', 'ultimate-multisite'));
	}

	/**
	 * Turns on WHOIS privacy for a domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function enable_whois_privacy(string $domain_name): array {

		return $this->update_setting($domain_name, ['privacy' => true], __('WHOIS privacy enabled successfully.', 'ultimate-multisite'));
	}

	/**
	 * Turns automatic renewal on or off.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param bool   $auto_renew  Whether the domain renews automatically.
	 * @return array
	 */
	public function update_auto_renew(string $domain_name, bool $auto_renew): array {

		return $this->update_setting($domain_name, ['auto_renew' => $auto_renew], __('Automatic renewal updated successfully.', 'ultimate-multisite'));
	}

	/**
	 * Requests the authorization code needed to transfer a domain away.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function get_epp_code(string $domain_name): array {

		$domain_name = $this->normalize_domain($domain_name);
		$response    = $this->client()->request('POST', 'registrations/' . rawurlencode($domain_name) . '/transfer-out');

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		return $this->success(
			(string) ($response['message'] ?? __('The transfer authorization code was requested.', 'ultimate-multisite')),
			[
				'domain'    => $domain_name,
				'auth_code' => (string) ($response['auth_code'] ?? ''),
			]
		);
	}

	/**
	 * Inbound transfers are not offered yet.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name     Full domain name.
	 * @param string $auth_code       Authorization code. Not used.
	 * @param array  $registrant_info Registrant contact details. Not used.
	 * @param array  $options         Transfer options. Not used.
	 * @return array
	 */
	public function transfer_domain(string $domain_name, string $auth_code, array $registrant_info, array $options = []): array {

		return $this->error(__('Ultimate Multisite Domains cannot transfer in domains registered elsewhere yet.', 'ultimate-multisite'));
	}

	/**
	 * Lists the DNS records of a domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @return array
	 */
	public function get_dns_records(string $domain_name): array {

		$domain_name = $this->normalize_domain($domain_name);
		$response    = $this->client()->get_dns_records($domain_name);

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		return [
			'success' => true,
			'message' => __('DNS records retrieved successfully.', 'ultimate-multisite'),
			'data'    => [
				'domain'  => $domain_name,
				'records' => array_values((array) ($response['records'] ?? [])),
			],
		];
	}

	/**
	 * Creates, updates or deletes a DNS record and shapes the result.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $method      HTTP method.
	 * @param string $domain_name Full domain name.
	 * @param string $record_id   Record ID. Empty when creating.
	 * @param array  $record_data Record data.
	 * @param string $message     Success message.
	 * @return array
	 */
	protected function write_dns_record($method, $domain_name, $record_id, array $record_data, $message) {

		$domain_name = $this->normalize_domain($domain_name);
		$response    = $this->client()->write_dns_record($method, $domain_name, $record_id, $record_data);

		if (is_wp_error($response)) {
			return $this->error($response);
		}

		return [
			'success' => true,
			'message' => $message,
			'data'    => [
				'domain'    => $domain_name,
				'record_id' => (string) ($response['record']['id'] ?? $record_id),
				'record'    => (array) ($response['record'] ?? []),
			],
		];
	}

	/**
	 * Adds a DNS record.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param array  $record_data Record data.
	 * @return array
	 */
	public function add_dns_record(string $domain_name, array $record_data): array {

		return $this->write_dns_record('POST', $domain_name, '', $record_data, __('DNS record added successfully.', 'ultimate-multisite'));
	}

	/**
	 * Updates a DNS record.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param string $record_id   Record ID.
	 * @param array  $record_data Record data.
	 * @return array
	 */
	public function update_dns_record(string $domain_name, string $record_id, array $record_data): array {

		return $this->write_dns_record('PATCH', $domain_name, $record_id, $record_data, __('DNS record updated successfully.', 'ultimate-multisite'));
	}

	/**
	 * Deletes a DNS record.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name Full domain name.
	 * @param string $record_id   Record ID.
	 * @param array  $record_data Optional record context. Not used.
	 * @return array
	 */
	public function delete_dns_record(string $domain_name, string $record_id, array $record_data = []): array {

		return $this->write_dns_record('DELETE', $domain_name, $record_id, [], __('DNS record deleted successfully.', 'ultimate-multisite'));
	}

	/**
	 * Inbound transfers are not offered yet.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function supports_transfers(): bool {

		return false;
	}

	/**
	 * DNS records are managed through the service.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function supports_dns(): bool {

		return true;
	}

	/**
	 * WHOIS privacy is available.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function supports_whois_privacy(): bool {

		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection() {

		return $this->get_integration()->test_connection();
	}
}
