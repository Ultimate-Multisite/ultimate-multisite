<?php
/**
 * Cloudflare Domain Mapping Capability.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Providers
 * @since 2.5.0
 */

namespace WP_Ultimo\Integrations\Providers\Cloudflare;

use Psr\Log\LogLevel;
use WP_Ultimo\Database\Domains\Domain_Stage;
use WP_Ultimo\Integrations\Base_Capability_Module;
use WP_Ultimo\Integrations\Capabilities\Domain_Mapping_Capability;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Cloudflare domain mapping capability module.
 *
 * @since 2.5.0
 */
class Cloudflare_Domain_Mapping extends Base_Capability_Module implements Domain_Mapping_Capability {

	/**
	 * Supported features.
	 *
	 * @since 2.5.0
	 * @var array
	 */
	protected array $supported_features = ['autossl'];

	/**
	 * Network option holding the per-domain full-zone onboarding state.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const ZONE_STATE_OPTION = 'wu_cloudflare_zone_state';

	/**
	 * Network option holding DNS records waiting for the zone to become active.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const DEFERRED_RECORDS_OPTION = 'wu_cloudflare_deferred_dns_records';

	/**
	 * Action Scheduler hook that polls a pending zone for activation.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const ZONE_CHECK_HOOK = 'wu_cloudflare_check_zone';

	/**
	 * Prefix of the comment stored on every record this integration creates.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const RECORD_COMMENT_PREFIX = 'ultimate-multisite:';

	/**
	 * Seconds to keep polling a pending zone before giving up (48 hours).
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	const ZONE_CHECK_WINDOW = 172800;

	/**
	 * {@inheritdoc}
	 */
	public function get_capability_id(): string {

		return 'domain-mapping';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title(): string {

		return __('Domain Mapping', 'ultimate-multisite');
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_explainer_lines(): array {

		$explainer_lines = [
			'will'     => [],
			'will_not' => [],
		];

		if (is_subdomain_install()) {
			$explainer_lines['will']['send_sub_domains'] = __('Add a new proxied subdomain to the configured CloudFlare zone whenever a new site gets created', 'ultimate-multisite');
		} elseif ( ! $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_SAAS_ZONE_ID')) {
			$explainer_lines['will']['subdirectory'] = __('Do nothing! The CloudFlare integration has no effect in subdirectory multisite installs such as this one', 'ultimate-multisite');
		}

		if ($this->get_cloudflare()->is_zone_onboarding_enabled()) {
			$explainer_lines['will']['send_domain'] = __('Add domain mappings as new CloudFlare zones in your account, show customers the nameservers to switch to, and publish the web and email DNS records once the zone is active', 'ultimate-multisite');
		} else {
			$explainer_lines['will_not']['send_domain'] = __('Add domain mappings as new CloudFlare zones (requires the Account ID to be configured)', 'ultimate-multisite');
		}

		if ($this->get_cloudflare()->get_credential('WU_CLOUDFLARE_SAAS_ZONE_ID')) {
			$explainer_lines['will']['custom_hostnames'] = __('Register custom domains as Cloudflare Custom Hostnames, enabling automatic SSL provisioning for mapped domains', 'ultimate-multisite');
		} else {
			$explainer_lines['will_not']['custom_hostnames'] = __('Register custom domains as Cloudflare Custom Hostnames (requires Custom Hostnames Zone ID to be configured)', 'ultimate-multisite');
		}

		return $explainer_lines;
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_hooks(): void {

		add_action('wu_add_domain', [$this, 'on_add_domain'], 10, 2);
		add_action('wu_remove_domain', [$this, 'on_remove_domain'], 10, 2);
		add_action('wu_add_subdomain', [$this, 'on_add_subdomain'], 10, 2);
		add_action('wu_remove_subdomain', [$this, 'on_remove_subdomain'], 10, 2);
		add_action('wu_domain_verification_initiated', [$this, 'publish_transactional_email_dns_records'], 10, 3);
		add_action('wu_publish_domain_dns_records', [$this, 'publish_domain_dns_records'], 10, 3);
		add_action(self::ZONE_CHECK_HOOK, [$this, 'check_zone_activation'], 10, 2);
		add_action('wu_domain_mapping_after_row', [$this, 'render_zone_notice']);
		add_action('wu_settings_transactional_email', [$this, 'register_transactional_dns_settings']);
		add_filter('wu_domain_dns_get_record', [$this, 'add_cloudflare_dns_entries'], 10, 2);
	}

	/**
	 * Registers transactional DNS automation settings.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function register_transactional_dns_settings(): void {

		wu_register_settings_field(
			'emails',
			'cloudflare_publish_transactional_dns',
			[
				'title'   => __('Publish transactional email DNS records in Cloudflare', 'ultimate-multisite'),
				'desc'    => __('Automatically creates or updates SPF and DKIM records supplied by configured transactional email providers when a matching active Cloudflare zone is available.', 'ultimate-multisite'),
				'type'    => 'toggle',
				'default' => true,
			]
		);

		wu_register_settings_field(
			'emails',
			'cloudflare_preserve_transactional_dmarc',
			[
				'title'   => __('Preserve existing Cloudflare DMARC records', 'ultimate-multisite'),
				'desc'    => __('Keeps existing _dmarc TXT or CNAME records intact and only creates provider-supplied DMARC records when none exist.', 'ultimate-multisite'),
				'type'    => 'toggle',
				'default' => true,
			]
		);
	}

	/**
	 * Publishes provider-supplied transactional email DNS records to Cloudflare.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain      The verified domain name.
	 * @param int    $site_id     The site ID associated with the domain.
	 * @param array  $dns_records Provider-supplied records shaped as type, name, and value.
	 * @return void
	 */
	public function publish_transactional_email_dns_records(string $domain, int $site_id, array $dns_records): void {

		$enabled = apply_filters(
			'wu_cloudflare_publish_transactional_dns_records',
			(bool) wu_get_setting('cloudflare_publish_transactional_dns', true),
			$domain,
			$site_id,
			$dns_records
		);

		if ( ! $enabled) {
			wu_log_add('integration-cloudflare', sprintf('Skipped transactional email DNS publication for "%s" because it is disabled.', $domain));

			return;
		}

		if (empty($dns_records)) {
			wu_log_add('integration-cloudflare', sprintf('Skipped transactional email DNS publication for "%s" because no records were supplied.', $domain));

			return;
		}

		$this->publish_records($domain, $site_id, $dns_records, ['CNAME', 'TXT'], 'transactional');
	}

	/**
	 * Publishes arbitrary provider DNS records to the domain's Cloudflare zone.
	 *
	 * Handles the `wu_publish_domain_dns_records` action. Each record is shaped
	 * as type, name, value, plus an optional priority (MX) and proxied flag.
	 * Mail-related records are never proxied, SPF includes are merged into the
	 * existing SPF record, and an existing DMARC record is preserved.
	 *
	 * When the domain's zone is not active yet (customer still has to change
	 * nameservers) the records are kept and published once it activates.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain      The domain name the records belong to.
	 * @param int    $site_id     The site ID associated with the domain.
	 * @param array  $dns_records Records shaped as type, name, value, optional priority and proxied.
	 * @return void
	 */
	public function publish_domain_dns_records(string $domain, int $site_id, array $dns_records): void {

		$enabled = apply_filters('wu_cloudflare_publish_domain_dns_records', true, $domain, $site_id, $dns_records);

		if ( ! $enabled || empty($dns_records)) {
			return;
		}

		$this->publish_records($domain, $site_id, $dns_records, ['A', 'AAAA', 'CNAME', 'MX', 'TXT'], 'domain');
	}

	/**
	 * Publishes records to the best matching active zone, or defers them.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain        The domain name.
	 * @param int    $site_id       The site ID.
	 * @param array  $dns_records   Raw provider records.
	 * @param array  $allowed_types Record types this caller may publish.
	 * @param string $context       Either `transactional` or `domain`.
	 * @return void
	 */
	private function publish_records(string $domain, int $site_id, array $dns_records, array $allowed_types, string $context): void {

		if ($this->is_claimed_by_other_customer($domain, $site_id)) {
			return;
		}

		$zone = $this->resolve_active_zone($domain);

		if ( ! $zone) {
			if ($this->get_cloudflare()->is_zone_onboarding_enabled() && $this->defer_dns_records($domain, $site_id, $dns_records, $context)) {
				wu_log_add('integration-cloudflare', sprintf('Deferred %1$s DNS records for "%2$s" until its Cloudflare zone is active.', $context, $domain));

				return;
			}

			wu_log_add('integration-cloudflare', sprintf('Skipped %1$s DNS publication for "%2$s" because no active Cloudflare zone was accessible.', $context, $domain), LogLevel::WARNING);

			return;
		}

		if ($this->publish_records_to_zone($zone, $domain, $site_id, $dns_records, $allowed_types, $context)) {
			return;
		}

		// Only an onboarded domain has a scheduled check that can retry later.
		if ($this->get_cloudflare()->is_zone_onboarding_enabled() && $this->get_zone_state($this->normalize_dns_name($domain))) {
			$this->defer_dns_records($domain, $site_id, $dns_records, $context);

			wu_log_add('integration-cloudflare', sprintf('Some %1$s DNS records for "%2$s" could not be published and will be retried.', $context, $domain), LogLevel::WARNING);
		}
	}

	/**
	 * Publishes records to a zone.
	 *
	 * @since n.e.x.t
	 *
	 * @param object $zone          The active Cloudflare zone.
	 * @param string $domain        The domain name.
	 * @param int    $site_id       The site ID.
	 * @param array  $dns_records   Raw provider records.
	 * @param array  $allowed_types Record types this caller may publish.
	 * @param string $context       Either `transactional` or `domain`.
	 * @return bool False when a Cloudflare request failed, so publishing again may help.
	 */
	private function publish_records_to_zone(object $zone, string $domain, int $site_id, array $dns_records, array $allowed_types, string $context): bool {

		$success = true;

		wu_log_add('integration-cloudflare', sprintf('Selected Cloudflare zone "%1$s" for %2$s DNS records on "%3$s".', $zone->name, $context, $domain));

		// Hosts that MX records point at must stay DNS-only, whatever their label is.
		$mx_targets    = [];
		$wants_proxied = false;

		foreach ($dns_records as $candidate) {
			$candidate = $this->normalize_transactional_dns_record((array) $candidate, $domain);

			if ($candidate && 'MX' === $candidate['type']) {
				$mx_targets[] = $this->normalize_dns_name($candidate['value']);
			}

			$wants_proxied = $wants_proxied || ! empty($candidate['proxied']);
		}

		if ($wants_proxied) {
			$zone_mx = $this->get_cloudflare_dns_records((string) $zone->id, '', 'MX');

			if (is_wp_error($zone_mx)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to look up the mail servers of "%1$s". Reason: %2$s', $domain, $zone_mx->get_error_message()), LogLevel::ERROR);

				return false;
			}

			foreach ($zone_mx as $mx_record) {
				$mx_targets[] = $this->normalize_dns_name((string) $mx_record->content);
			}
		}

		foreach ($dns_records as $record) {
			$record = $this->normalize_transactional_dns_record((array) $record, $domain);

			if ( ! $record) {
				wu_log_add('integration-cloudflare', sprintf('Skipped invalid %1$s DNS record for "%2$s".', $context, $domain), LogLevel::WARNING);

				continue;
			}

			if (in_array($record['name'], $mx_targets, true)) {
				$record['proxied'] = false;
			}

			if ('domain' === $context) {
				$record['append'] = $this->is_multi_value_record($record);
				$skip             = apply_filters('wu_cloudflare_skip_domain_dns_record', false, $record, $domain, $site_id, $zone);
			} else {
				$skip = apply_filters('wu_cloudflare_skip_transactional_dns_record', false, $record, $domain, $site_id, $zone);
			}

			if ($skip) {
				wu_log_add('integration-cloudflare', sprintf('Skipped %1$s DNS record "%2$s" (%3$s) by filter.', $context, $record['name'], $record['type']));

				continue;
			}

			if ( ! in_array($record['type'], $allowed_types, true)) {
				wu_log_add('integration-cloudflare', sprintf('Skipped unsupported %1$s DNS record "%2$s" (%3$s).', $context, $record['name'], $record['type']), LogLevel::WARNING);

				continue;
			}

			if ('TXT' === $record['type'] && $this->is_spf_record($record['value'])) {
				$success = $this->upsert_spf_record($zone->id, $record, $domain) && $success;

				continue;
			}

			if ($this->is_dmarc_record($record)) {
				$success = $this->upsert_dmarc_record($zone->id, $record, $domain) && $success;

				continue;
			}

			$published = $this->upsert_dns_record($zone->id, $record, $domain);

			if ($published && 'MX' === $record['type']) {
				$published = $this->unproxy_mail_host($zone, $this->normalize_dns_name($record['value']));
			}

			$success = $published && $success;
		}

		return $success;
	}

	/**
	 * Turns off proxying on email records published earlier at a host that now receives mail.
	 *
	 * Web records and the customer's own records are left alone.
	 *
	 * @since n.e.x.t
	 *
	 * @param object $zone     The Cloudflare zone.
	 * @param string $hostname The MX target.
	 * @return bool False when a Cloudflare request failed.
	 */
	private function unproxy_mail_host(object $zone, string $hostname): bool {

		$zone_name = $this->normalize_dns_name((string) $zone->name);

		if ($hostname !== $zone_name && ! str_ends_with($hostname, '.' . $zone_name)) {
			return true;
		}

		$response = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/{$zone->id}/dns_records/", 'GET', ['name' => $hostname]);

		if (is_wp_error($response)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to look up the mail server "%1$s". Reason: %2$s', $hostname, $response->get_error_message()), LogLevel::ERROR);

			return false;
		}

		$success = true;

		foreach ((array) ($response->result ?? []) as $record) {
			if (empty($record->proxied) || self::RECORD_COMMENT_PREFIX . 'email' !== (string) ($record->comment ?? '')) {
				continue;
			}

			$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/{$zone->id}/dns_records/{$record->id}", 'PATCH', ['proxied' => false]);

			if (is_wp_error($result)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to set "%1$s" to DNS only. Reason: %2$s', $hostname, $result->get_error_message()), LogLevel::ERROR);

				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Whether several records of this type/name may legitimately coexist.
	 *
	 * MX sets and apex TXT records (site verification, etc.) are additive, so
	 * publishing one must never overwrite another. Underscore-prefixed labels
	 * (`_domainkey`, `_amazonses`, ...) hold a single current value.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $record Normalized record.
	 * @return bool
	 */
	private function is_multi_value_record(array $record): bool {

		if ('MX' === $record['type']) {
			return true;
		}

		if ('TXT' !== $record['type']) {
			return false;
		}

		$first_label = strtok($record['name'], '.');

		return ! str_starts_with((string) $first_label, '_') && ! str_contains($record['name'], '._domainkey.');
	}

	/**
	 * Finds the longest matching active Cloudflare zone for a domain.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @return object|null
	 */
	private function find_best_zone_for_domain(string $domain): ?object {

		$domain = $this->normalize_dns_name($domain);
		$zones  = [];

		$default_zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_ZONE_ID');

		if ($default_zone_id) {
			$default_zone = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$default_zone_id");

			if ( ! is_wp_error($default_zone) && ! empty($default_zone->result) && $this->is_zone_usable($default_zone->result)) {
				$zones[ $default_zone->result->id ] = $default_zone->result;
			}
		}

		$zone_query = ['status' => 'active'];
		$account_id = $this->get_cloudflare()->get_account_id();

		if ('' !== $account_id) {
			$zone_query['account.id'] = $account_id;
		}

		$cloudflare_zones = $this->get_cloudflare()->cloudflare_api_call(
			'client/v4/zones',
			'GET',
			$zone_query
		);

		if (is_wp_error($cloudflare_zones)) {
			wu_log_add('integration-cloudflare', sprintf('Could not list Cloudflare zones while publishing transactional DNS for "%s". Reason: %s', $domain, $cloudflare_zones->get_error_message()), LogLevel::WARNING);
		} else {
			foreach ((array) $cloudflare_zones->result as $zone) {
				if ($this->is_zone_usable($zone)) {
					$zones[ $zone->id ] = $zone;
				}
			}
		}

		$best_zone = null;
		$best_size = 0;

		foreach ($zones as $zone) {
			$zone_name = $this->normalize_dns_name((string) ($zone->name ?? ''));

			if ( ! $zone_name) {
				continue;
			}

			if ($domain !== $zone_name && ! str_ends_with($domain, '.' . $zone_name)) {
				continue;
			}

			$zone_size = strlen($zone_name);

			if ($zone_size > $best_size) {
				$best_zone = $zone;
				$best_size = $zone_size;
			}
		}

		return $best_zone;
	}

	/**
	 * Whether a zone may receive records: when an Account ID is configured it
	 * must be active and belong to that account. Without one nothing would
	 * publish the records later, so the zone's status is not considered.
	 *
	 * @since n.e.x.t
	 *
	 * @param object $zone Cloudflare zone.
	 * @return bool
	 */
	private function is_zone_usable(object $zone): bool {

		if ( ! $this->get_cloudflare()->is_zone_onboarding_enabled()) {
			return true;
		}

		return 'active' === strtolower((string) ($zone->status ?? '')) && $this->is_zone_in_account($zone);
	}

	/**
	 * Whether a zone belongs to the configured account (always true when none is configured).
	 *
	 * @since n.e.x.t
	 *
	 * @param object $zone Cloudflare zone.
	 * @return bool
	 */
	private function is_zone_in_account(object $zone): bool {

		$account_id = $this->get_cloudflare()->get_account_id();

		if ('' === $account_id) {
			return true;
		}

		return isset($zone->account->id) && $account_id === (string) $zone->account->id;
	}

	/**
	 * Normalizes a provider-supplied DNS record.
	 *
	 * @since 2.5.0
	 *
	 * @param array  $record Provider-supplied record.
	 * @param string $domain Domain name.
	 * @return array|null
	 */
	private function normalize_transactional_dns_record(array $record, string $domain): ?array {

		$type  = strtoupper((string) ($record['type'] ?? ''));
		$name  = $this->normalize_dns_name((string) ($record['name'] ?? $domain));
		$value = trim((string) ($record['value'] ?? $record['content'] ?? ''));

		// `@` is the conventional shorthand for the domain itself.
		if ('@' === $name) {
			$name = $this->normalize_dns_name($domain);
		}

		if ('' === $type || '' === $name || '' === $value) {
			return null;
		}

		$normalized = [
			'type'  => $type,
			'name'  => $name,
			'value' => $value,
		];

		if (isset($record['priority']) && is_numeric($record['priority'])) {
			$normalized['priority'] = max(0, min(65535, (int) $record['priority']));
		}

		if (isset($record['proxied'])) {
			$normalized['proxied'] = (bool) $record['proxied'];
		}

		return apply_filters('wu_cloudflare_normalize_transactional_dns_record', $normalized, $record, $domain);
	}

	/**
	 * Normalizes a DNS name for Cloudflare lookups.
	 *
	 * @since 2.5.0
	 *
	 * @param string $name DNS name.
	 * @return string
	 */
	private function normalize_dns_name(string $name): string {

		return strtolower(rtrim(trim($name), '.'));
	}

	/**
	 * Checks if a TXT value is an SPF record.
	 *
	 * @since 2.5.0
	 *
	 * @param string $value TXT value.
	 * @return bool
	 */
	private function is_spf_record(string $value): bool {

		return str_starts_with(strtolower(trim($value)), 'v=spf1');
	}

	/**
	 * Checks if a record targets DMARC.
	 *
	 * @since 2.5.0
	 *
	 * @param array $record DNS record.
	 * @return bool
	 */
	private function is_dmarc_record(array $record): bool {

		return str_starts_with($record['name'], '_dmarc.');
	}

	/**
	 * Creates or updates a single SPF TXT record without creating duplicates.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id Cloudflare zone ID.
	 * @param array  $record  Normalized SPF record.
	 * @param string $domain  Domain name.
	 * @return bool False when a Cloudflare request failed.
	 */
	private function upsert_spf_record(string $zone_id, array $record, string $domain): bool {

		$existing_records = $this->get_cloudflare_dns_records($zone_id, $record['name'], 'TXT');

		if (is_wp_error($existing_records)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to look up SPF record "%1$s" for "%2$s". Reason: %3$s', $record['name'], $domain, $existing_records->get_error_message()), LogLevel::ERROR);

			return false;
		}

		$spf_record = null;

		foreach ($existing_records as $existing_record) {
			if ($this->is_spf_record((string) $existing_record->content)) {
				$spf_record = $existing_record;

				break;
			}
		}

		if ($spf_record) {
			$merged_value = $this->merge_spf_record((string) $spf_record->content, $record['value'], $domain);

			if ($merged_value === (string) $spf_record->content) {
				wu_log_add('integration-cloudflare', sprintf('Skipped SPF record "%s" because the required includes already exist.', $record['name']));

				return true;
			}

			return $this->update_dns_record($zone_id, (string) $spf_record->id, $record, $merged_value, $domain);
		}

		return $this->create_dns_record($zone_id, $record, $record['value'], $domain);
	}

	/**
	 * Creates or updates a DMARC record while preserving existing records by default.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id Cloudflare zone ID.
	 * @param array  $record  Normalized DMARC record.
	 * @param string $domain  Domain name.
	 * @return bool False when a Cloudflare request failed.
	 */
	private function upsert_dmarc_record(string $zone_id, array $record, string $domain): bool {

		$preserve = apply_filters('wu_cloudflare_preserve_transactional_dmarc', (bool) wu_get_setting('cloudflare_preserve_transactional_dmarc', true), $record, $domain);
		$existing = [];

		foreach (['TXT', 'CNAME'] as $type) {
			$records = $this->get_cloudflare_dns_records($zone_id, $record['name'], $type);

			if (is_wp_error($records)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to look up DMARC record "%1$s" for "%2$s". Reason: %3$s', $record['name'], $domain, $records->get_error_message()), LogLevel::ERROR);

				return false;
			}

			$existing = array_merge($existing, $records);
		}

		if ($preserve && ! empty($existing)) {
			wu_log_add('integration-cloudflare', sprintf('Skipped DMARC record "%s" because an existing DMARC TXT or CNAME record is preserved.', $record['name']));

			return true;
		}

		return $this->upsert_dns_record($zone_id, $record, $domain);
	}

	/**
	 * Creates or updates a non-SPF DNS record.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id Cloudflare zone ID.
	 * @param array  $record  Normalized DNS record.
	 * @param string $domain  Domain name.
	 * @return bool False when a Cloudflare request failed.
	 */
	private function upsert_dns_record(string $zone_id, array $record, string $domain): bool {

		$existing_records = $this->get_cloudflare_dns_records($zone_id, $record['name'], $record['type']);

		if (is_wp_error($existing_records)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to look up DNS record "%1$s" (%2$s) for "%3$s". Reason: %4$s', $record['name'], $record['type'], $domain, $existing_records->get_error_message()), LogLevel::ERROR);

			return false;
		}

		if ( ! empty($record['append'])) {
			return $this->upsert_additive_record($zone_id, $existing_records, $record, $domain);
		}

		$existing_record = $existing_records[0] ?? null;

		if ($existing_record) {
			$proxy_matches = ! in_array($record['type'], ['A', 'AAAA', 'CNAME'], true)
				|| (bool) ($existing_record->proxied ?? false) === $this->should_proxy_record($record);

			if ($record['value'] === (string) $existing_record->content && $proxy_matches) {
				wu_log_add('integration-cloudflare', sprintf('Skipped DNS record "%1$s" (%2$s) because it already matches Cloudflare.', $record['name'], $record['type']));

				return true;
			}

			return $this->update_dns_record($zone_id, (string) $existing_record->id, $record, $record['value'], $domain);
		}

		return $this->create_dns_record($zone_id, $record, $record['value'], $domain);
	}

	/**
	 * Adds a record to a name that may hold several (MX, apex TXT) without overwriting others.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id          Cloudflare zone ID.
	 * @param array  $existing_records Existing records of the same name and type.
	 * @param array  $record           Normalized DNS record.
	 * @param string $domain           Domain name.
	 * @return bool False when a Cloudflare request failed.
	 */
	private function upsert_additive_record(string $zone_id, array $existing_records, array $record, string $domain): bool {

		$wanted = $this->normalize_record_content($record['type'], $record['value']);

		foreach ($existing_records as $existing_record) {
			if ($wanted !== $this->normalize_record_content($record['type'], (string) $existing_record->content)) {
				continue;
			}

			$same_priority = ! isset($record['priority']) || (int) ($existing_record->priority ?? 0) === $record['priority'];

			if ($same_priority) {
				wu_log_add('integration-cloudflare', sprintf('Skipped DNS record "%1$s" (%2$s) because it already matches Cloudflare.', $record['name'], $record['type']));

				return true;
			}

			return $this->update_dns_record($zone_id, (string) $existing_record->id, $record, $record['value'], $domain);
		}

		return $this->create_dns_record($zone_id, $record, $record['value'], $domain);
	}

	/**
	 * Normalizes record content for comparison (case, quotes, trailing dot).
	 *
	 * @since n.e.x.t
	 *
	 * @param string $type  Record type.
	 * @param string $value Record content.
	 * @return string
	 */
	private function normalize_record_content(string $type, string $value): string {

		if ('TXT' === $type) {
			return trim($value, " \t\n\r\0\x0B\"");
		}

		return strtolower(rtrim(trim($value), '.'));
	}

	/**
	 * Retrieves Cloudflare DNS records by name and type.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id Cloudflare zone ID.
	 * @param string $name    Record name, or an empty string for every name in the zone.
	 * @param string $type    Record type.
	 * @return array|\WP_Error
	 */
	private function get_cloudflare_dns_records(string $zone_id, string $name, string $type) {

		$query = ['type' => $type];

		if ('' !== $name) {
			$query['name'] = $name;
		} else {
			$query['per_page'] = 100;
		}

		$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/", 'GET', $query);

		if (is_wp_error($result)) {
			return $result;
		}

		return (array) ($result->result ?? []);
	}

	/**
	 * Merges transactional provider SPF includes into an existing SPF record.
	 *
	 * @since 2.5.0
	 *
	 * @param string $existing Existing SPF value.
	 * @param string $incoming Provider-supplied SPF value.
	 * @param string $domain   Domain name.
	 * @return string
	 */
	private function merge_spf_record(string $existing, string $incoming, string $domain): string {

		$existing_parts = preg_split('/\s+/', trim($existing));
		$incoming_parts = preg_split('/\s+/', trim($incoming));
		$merged_parts   = $existing_parts ?: ['v=spf1'];

		foreach ((array) $incoming_parts as $part) {
			if ( ! str_starts_with($part, 'include:') || in_array($part, $merged_parts, true)) {
				continue;
			}

			$insert_at = max(1, count($merged_parts) - 1);
			array_splice($merged_parts, $insert_at, 0, [$part]);
		}

		return apply_filters('wu_cloudflare_merged_spf_record', implode(' ', $merged_parts), $existing, $incoming, $domain);
	}

	/**
	 * Creates a Cloudflare DNS record.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id Cloudflare zone ID.
	 * @param array  $record  Normalized DNS record.
	 * @param string $value   Record content.
	 * @param string $domain  Domain name.
	 * @return bool Whether the record was created.
	 */
	private function create_dns_record(string $zone_id, array $record, string $value, string $domain): bool {

		$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/", 'POST', $this->get_dns_record_payload($record, $value));

		if (is_wp_error($result)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to create DNS record "%1$s" (%2$s) for "%3$s". Reason: %4$s', $record['name'], $record['type'], $domain, $result->get_error_message()), LogLevel::ERROR);

			return false;
		}

		wu_log_add('integration-cloudflare', sprintf('Created DNS record "%1$s" (%2$s) in Cloudflare for "%3$s".', $record['name'], $record['type'], $domain));

		return true;
	}

	/**
	 * Updates a Cloudflare DNS record.
	 *
	 * @since 2.5.0
	 *
	 * @param string $zone_id   Cloudflare zone ID.
	 * @param string $record_id Cloudflare DNS record ID.
	 * @param array  $record    Normalized DNS record.
	 * @param string $value     Record content.
	 * @param string $domain    Domain name.
	 * @return bool Whether the record was updated.
	 */
	private function update_dns_record(string $zone_id, string $record_id, array $record, string $value, string $domain): bool {

		$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/$record_id", 'PUT', $this->get_dns_record_payload($record, $value));

		if (is_wp_error($result)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to update DNS record "%1$s" (%2$s) for "%3$s". Reason: %4$s', $record['name'], $record['type'], $domain, $result->get_error_message()), LogLevel::ERROR);

			return false;
		}

		wu_log_add('integration-cloudflare', sprintf('Updated DNS record "%1$s" (%2$s) in Cloudflare for "%3$s".', $record['name'], $record['type'], $domain));

		return true;
	}

	/**
	 * Builds a Cloudflare DNS API payload.
	 *
	 * Every record is tagged with a comment so removal can tell the records
	 * this integration created apart from the customer's own. Records are
	 * DNS-only unless they are web records or explicitly asked to be proxied
	 * and are not mail-related.
	 *
	 * @since 2.5.0
	 *
	 * @param array  $record Normalized DNS record.
	 * @param string $value  Record content.
	 * @return array
	 */
	private function get_dns_record_payload(array $record, string $value): array {

		$purpose = (string) ($record['purpose'] ?? 'email');

		$payload = [
			'type'    => $record['type'],
			'name'    => $record['name'],
			'content' => $value,
			'ttl'     => 1,
			'proxied' => $this->should_proxy_record($record),
			'comment' => self::RECORD_COMMENT_PREFIX . $purpose,
		];

		if ('MX' === $record['type']) {
			$payload['priority'] = (int) ($record['priority'] ?? 10);
		}

		return $payload;
	}

	/**
	 * Decides whether a record may be proxied by Cloudflare.
	 *
	 * Only A, AAAA and CNAME records can be proxied, and mail-related names
	 * (MX targets, autodiscover, DKIM, tracking CNAMEs, ...) never are: the
	 * proxy only carries HTTP(S), so proxying them breaks mail delivery and
	 * client autodiscovery.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $record Normalized DNS record.
	 * @return bool
	 */
	private function should_proxy_record(array $record): bool {

		if ( ! in_array($record['type'], ['A', 'AAAA', 'CNAME'], true) || empty($record['proxied'])) {
			return false;
		}

		if ('web' !== ($record['purpose'] ?? '') && $this->is_mail_record_name($record['name'])) {
			return false;
		}

		return (bool) apply_filters('wu_cloudflare_proxy_dns_record', true, $record);
	}

	/**
	 * Whether a DNS name belongs to mail or mail-provider infrastructure.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $name Normalized DNS name.
	 * @return bool
	 */
	private function is_mail_record_name(string $name): bool {

		$first_label = (string) strtok($name, '.');

		if (str_contains($name, '._domainkey.') || str_starts_with($first_label, '_')) {
			return true;
		}

		return 1 === preg_match('/^(mail\d*|smtp\d*|imap\d*|pop3?\d*|webmail|mx\d*|autodiscover|autoconfig|enterprise.*|lyncdiscover|sip|msoid|email|em\d*|send|bounce|click|track(ing)?|links?|selector\d+)$/', $first_label);
	}

	/**
	 * Gets the parent Cloudflare_Integration for API calls.
	 *
	 * @since 2.5.0
	 * @return Cloudflare_Integration
	 */
	private function get_cloudflare(): Cloudflare_Integration {

		/** @var Cloudflare_Integration */
		return $this->get_integration();
	}

	/**
	 * Ensures a Cloudflare zone exists for a mapped domain.
	 *
	 * Reuses a zone the account already has (including the configured default
	 * zone), otherwise creates a full zone for the registrable domain. Safe to
	 * call repeatedly: it never creates a second zone for the same domain.
	 * Requires the Cloudflare Account ID to be configured.
	 *
	 * Fires `wu_cloudflare_zone_pending` while the customer still has to change
	 * nameservers and `wu_cloudflare_zone_activated` once the zone is active.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site the domain belongs to, or 0 to use the site it is mapped to.
	 * @return array|\WP_Error Array with zone_id, status and name_servers, or an error.
	 */
	public function ensure_zone(string $domain, int $site_id) {

		$cloudflare = $this->get_cloudflare();

		if ( ! $cloudflare->is_zone_onboarding_enabled()) {
			return new \WP_Error('cloudflare-zone-onboarding-disabled', __('Set the Cloudflare Account ID to create zones for mapped domains.', 'ultimate-multisite'));
		}

		$domain = $this->normalize_dns_name($domain);

		if ('' === $domain || ! str_contains($domain, '.')) {
			return new \WP_Error('cloudflare-invalid-domain', __('A fully qualified domain name is required to create a Cloudflare zone.', 'ultimate-multisite'));
		}

		if ( ! $site_id) {
			$model   = wu_get_domain_by_domain($domain);
			$site_id = $model ? (int) $model->get_site_id() : 0;
		}

		if ($this->is_claimed_by_other_customer($domain, $site_id)) {
			return new \WP_Error('cloudflare-domain-not-owned', __('This domain is a subdomain of a domain that belongs to another customer.', 'ultimate-multisite'));
		}

		$apex  = $this->get_registrable_domain($domain);
		$state = $this->get_zone_state($domain);
		$zone  = $this->find_existing_zone($domain, $apex);

		if (is_wp_error($zone)) {
			return $zone;
		}

		$created     = ! empty($state['created']);
		$created_now = false;

		if (null === $zone) {
			$zone = $cloudflare->create_zone($apex);

			if (is_wp_error($zone)) {
				if ( ! $this->is_zone_exists_error($zone)) {
					return $zone;
				}

				// Another request created it first: find and reuse.
				$zone = $this->find_existing_zone($domain, $apex);

				if (is_wp_error($zone)) {
					return $zone;
				}

				if (null === $zone) {
					return new \WP_Error(
						'cloudflare-zone-unavailable',
						sprintf(
						// translators: %s is a domain name.
						__('The domain %s already exists in Cloudflare, but not in the configured account.', 'ultimate-multisite'),
						$apex
					)
						);
				}
			} else {
				$created     = true;
				$created_now = true;
			}
		}

		// A replacement zone (the old one was deleted outside the plugin) starts onboarding from scratch.
		if ( ! empty($state['zone_id']) && (string) $state['zone_id'] !== (string) $zone->id) {
			unset($state['complete'], $state['done'], $state['pending_notified'], $state['gave_up'], $state['since'], $state['attempts']);

			$created = $created_now;
		}

		// The first zone gets a full polling window, however many attempts it took to create it.
		if ( ! empty($state['gave_up']) || empty($state['zone_id'])) {
			unset($state['gave_up'], $state['since']);

			$state['attempts'] = 0;
		}

		$state = array_merge(
			$state,
			[
				'zone_id'      => (string) $zone->id,
				'zone_name'    => $this->normalize_dns_name((string) ($zone->name ?? $apex)),
				'status'       => strtolower((string) ($zone->status ?? 'pending')),
				'name_servers' => $this->get_zone_name_servers($zone),
				'site_id'      => $site_id,
				'created'      => $created,
			]
		);

		$state['since'] ??= time();

		$state = $this->advance_zone($domain, $site_id, $state);

		return [
			'zone_id'      => $state['zone_id'],
			'status'       => $state['status'],
			'name_servers' => $state['name_servers'],
		];
	}

	/**
	 * Starts zone onboarding for a mapped domain when an Account ID is configured.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @return void
	 */
	private function maybe_onboard_zone(string $domain, int $site_id): void {

		if ( ! $this->get_cloudflare()->is_zone_onboarding_enabled()) {
			return;
		}

		if ($this->is_network_domain($domain)) {
			wu_log_add('integration-cloudflare', sprintf('Skipped zone onboarding for "%s" because it belongs to the network domain.', $domain));

			return;
		}

		$result = $this->ensure_zone($domain, $site_id);

		if (is_wp_error($result)) {
			wu_log_add('integration-cloudflare', sprintf('Could not onboard a Cloudflare zone for "%1$s". Reason: %2$s', $domain, $result->get_error_message()), LogLevel::ERROR);

			$this->schedule_onboarding_retry($domain, $site_id, $result);

			return;
		}

		wu_log_add('integration-cloudflare', sprintf('Cloudflare zone "%1$s" for "%2$s" is %3$s.', $result['zone_id'], $domain, $result['status']));
	}

	/**
	 * Schedules another onboarding attempt for a domain that has no zone yet.
	 *
	 * @since n.e.x.t
	 *
	 * @param string         $domain  The mapped domain.
	 * @param int            $site_id The site ID.
	 * @param \WP_Error|null $error   Why the last attempt failed, if there was one.
	 * @return void
	 */
	private function schedule_onboarding_retry(string $domain, int $site_id, ?\WP_Error $error = null): void {

		$domain = $this->normalize_dns_name($domain);
		$state  = $this->get_zone_state($domain);

		if ( ! empty($state['zone_id'])) {
			return;
		}

		$permanent = ['cloudflare-zone-onboarding-disabled', 'cloudflare-invalid-domain', 'cloudflare-domain-not-owned', 'cloudflare-zone-unavailable'];

		if ($error && in_array($error->get_error_code(), $permanent, true)) {
			delete_network_option(null, $this->get_domain_option_name(self::ZONE_STATE_OPTION, $domain));

			return;
		}

		// Trying again after giving up starts a new window.
		if ( ! empty($state['gave_up'])) {
			$state = [];
		}

		$state['site_id']    = $site_id;
		$state['since']    ??= time();
		$state['attempts'] ??= 0;

		$this->save_zone_state($domain, $state);
		$this->schedule_zone_check($domain, $site_id, $state);
	}

	/**
	 * Moves a zone forward from whatever status Cloudflare reports.
	 *
	 * Active zones run the (resumable) activation stages, pending zones notify
	 * once and keep being polled, and any other status is only recorded.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @param array  $state   Stored zone state.
	 * @return array The updated state.
	 */
	private function advance_zone(string $domain, int $site_id, array $state): array {

		if ('active' === $state['status']) {
			$state = $this->complete_activation($domain, $site_id, $state);

			if (empty($state['complete'])) {
				$this->schedule_zone_check($domain, $site_id, $state);
			}

			return $state;
		}

		if ( ! in_array($state['status'], ['pending', 'initializing'], true)) {
			$this->save_zone_state($domain, $state);

			wu_log_add('integration-cloudflare', sprintf('Cloudflare zone "%1$s" for "%2$s" has status "%3$s"; no further checks scheduled.', $state['zone_id'], $domain, $state['status']), LogLevel::WARNING);

			return $state;
		}

		$state['attempts'] = (int) ($state['attempts'] ?? 0);

		// The import scan finishes some time after the zone is created, so sweep a few times.
		if ( ! empty($state['created']) && $state['attempts'] <= 6) {
			$this->sanitize_imported_records($state['zone_id'], $domain, $site_id);
		}

		$notify = empty($state['pending_notified']);

		$state['pending_notified'] = true;

		$this->save_zone_state($domain, $state);

		if ($notify) {
			/**
			 * Fires when a mapped domain's Cloudflare zone is waiting for the customer to change nameservers.
			 *
			 * @since n.e.x.t
			 *
			 * @param string   $domain       The mapped domain.
			 * @param int      $site_id      The site ID.
			 * @param string[] $name_servers The nameservers the customer must use.
			 */
			do_action('wu_cloudflare_zone_pending', $domain, $site_id, $state['name_servers']);
		}

		$this->schedule_zone_check($domain, $site_id, $state);

		return $state;
	}

	/**
	 * Runs the post-activation stages, skipping any that already completed.
	 *
	 * Stages: sanitize imported records, fire the activation hook, publish web
	 * records, publish deferred records, re-check the domain mapping. Progress
	 * is stored after each stage so a failure resumes where it stopped.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @param array  $state   Stored zone state, with status "active".
	 * @return array The updated state.
	 */
	private function complete_activation(string $domain, int $site_id, array $state): array {

		if ( ! empty($state['complete'])) {
			return $state;
		}

		$stages = ['sanitized', 'activated', 'web', 'deferred', 'recheck'];
		$done   = (array) ($state['done'] ?? []);
		$zone   = $state['zone_id'];

		// Persist the active status first: record publication resolves the zone from the stored state.
		$state['done'] = $done;

		$this->save_zone_state($domain, $state);

		if ( ! in_array('sanitized', $done, true)) {
			// Only a zone created for this mapping is swept; an existing zone's records are never touched.
			if (empty($state['created']) || $this->sanitize_imported_records($zone, $domain, $site_id)) {
				$done[] = 'sanitized';
			}
		}

		if ( ! in_array('activated', $done, true)) {
			$done[]        = 'activated';
			$state['done'] = $done;

			// Failed stages get a full retry window, however long the nameserver change took.
			$state['since']    = time();
			$state['attempts'] = 0;

			$this->save_zone_state($domain, $state);

			/**
			 * Fires once when a mapped domain's Cloudflare zone becomes active.
			 *
			 * @since n.e.x.t
			 *
			 * @param string $domain  The mapped domain.
			 * @param int    $site_id The site ID.
			 * @param string $zone_id The Cloudflare zone ID.
			 */
			do_action('wu_cloudflare_zone_activated', $domain, $site_id, $zone);
		}

		if ( ! in_array('web', $done, true) && $this->publish_web_records($domain, $site_id, $zone, ! empty($state['created']))) {
			$done[] = 'web';
		}

		if ( ! in_array('deferred', $done, true) && $this->publish_deferred_records($domain)) {
			$done[] = 'deferred';
		}

		if (in_array('web', $done, true) && ! in_array('recheck', $done, true)) {
			$this->trigger_domain_recheck($domain);

			$done[] = 'recheck';
		}

		$state['done']     = $done;
		$state['complete'] = ! array_diff($stages, $done);

		$this->save_zone_state($domain, $state);

		return $state;
	}

	/**
	 * Polls a pending zone and advances it, or retries creating it. Runs from Action Scheduler.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @return void
	 */
	public function check_zone_activation($domain, $site_id): void {

		$domain  = $this->normalize_dns_name((string) $domain);
		$site_id = (int) $site_id;
		$state   = $this->get_zone_state($domain);

		if (empty($state) || ! $this->get_cloudflare()->is_zone_onboarding_enabled()) {
			return;
		}

		// The parent domain may have been mapped by its owner while this one was waiting.
		if ($this->is_claimed_by_other_customer($domain, $site_id)) {
			$this->delete_zone_state($domain);

			$model = wu_get_domain_by_domain($domain);

			if ($model) {
				$model->update_meta('cloudflare_zone_status', '');
				$model->update_meta('cloudflare_zone_stalled', '');
			}

			return;
		}

		$state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;

		if (empty($state['zone_id'])) {
			$this->save_zone_state($domain, $state);
			$this->maybe_onboard_zone($domain, $site_id);

			return;
		}

		$zone = $this->get_cloudflare()->get_zone($state['zone_id']);

		if (is_wp_error($zone)) {
			wu_log_add('integration-cloudflare', sprintf('Could not check Cloudflare zone "%1$s" for "%2$s". Reason: %3$s', $state['zone_id'], $domain, $zone->get_error_message()), LogLevel::WARNING);

			$this->save_zone_state($domain, $state);
			$this->schedule_zone_check($domain, $site_id, $state);

			return;
		}

		$state['status'] = strtolower((string) ($zone->status ?? $state['status'] ?? 'pending'));

		$name_servers = $this->get_zone_name_servers($zone);

		if ($name_servers) {
			$state['name_servers'] = $name_servers;
		}

		$this->advance_zone($domain, $site_id, $state);
	}

	/**
	 * Schedules the next activation check with a growing delay.
	 *
	 * Stops, and records that it gave up, once the polling window has passed.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @param array  $state   Stored zone state.
	 * @return void
	 */
	private function schedule_zone_check(string $domain, int $site_id, array $state): void {

		if (time() - (int) ($state['since'] ?? time()) > self::ZONE_CHECK_WINDOW) {
			if ('active' !== ($state['status'] ?? '')) {
				$state['status'] = 'expired';
			}

			$state['gave_up'] = true;

			$this->save_zone_state($domain, $state);

			wu_log_add('integration-cloudflare', sprintf('Stopped checking Cloudflare zone "%1$s" for "%2$s" after 48 hours.', $state['zone_id'] ?? '', $domain), LogLevel::WARNING);

			return;
		}

		$args = [$domain, $site_id];

		// An int is a pending future run; true means the current run is in progress.
		if (is_int(wu_next_scheduled_action(self::ZONE_CHECK_HOOK, $args, 'domain'))) {
			return;
		}

		$attempts = (int) ($state['attempts'] ?? 0);
		$delay    = min(2 * HOUR_IN_SECONDS, 300 * (2 ** min($attempts, 5)));

		/**
		 * Filters the delay in seconds before the next Cloudflare zone activation check.
		 *
		 * @since n.e.x.t
		 *
		 * @param int    $delay    Seconds until the next check.
		 * @param int    $attempts Checks made so far.
		 * @param string $domain   The mapped domain.
		 */
		$delay = (int) apply_filters('wu_cloudflare_zone_check_delay', $delay, $attempts, $domain);

		wu_schedule_single_action(time() + max(1, $delay), self::ZONE_CHECK_HOOK, $args, 'domain');
	}

	/**
	 * Finds a zone the account already has for a domain.
	 *
	 * Looks at the configured default zone first, then at the domain and each
	 * parent down to the registrable domain. Pending zones count: it must not
	 * be created a second time while the customer is still switching nameservers.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain The mapped domain.
	 * @param string $apex   Its registrable domain.
	 * @return object|null|\WP_Error The zone, null when there is none, or an error when listing failed.
	 */
	private function find_existing_zone(string $domain, string $apex) {

		$cloudflare      = $this->get_cloudflare();
		$default_zone_id = $cloudflare->get_credential('WU_CLOUDFLARE_ZONE_ID');

		if ($default_zone_id) {
			$default_zone = $cloudflare->get_zone($default_zone_id);

			if ( ! is_wp_error($default_zone) && $this->is_zone_in_account($default_zone)) {
				$zone_name = $this->normalize_dns_name((string) ($default_zone->name ?? ''));

				if ($zone_name && ($domain === $zone_name || str_ends_with($domain, '.' . $zone_name))) {
					return $default_zone;
				}
			}
		}

		$candidates = [];
		$current    = $domain;

		while ($current !== $apex && str_ends_with($current, '.' . $apex)) {
			$candidates[] = $current;
			$current      = substr($current, (int) strpos($current, '.') + 1);
		}

		$candidates[] = $apex;

		foreach ($candidates as $candidate) {
			$zone = $cloudflare->find_zone_by_name($candidate);

			if (is_wp_error($zone) || $zone) {
				return $zone;
			}
		}

		return null;
	}

	/**
	 * Finds the zone to publish records into, preferring the onboarded zone.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain The domain name.
	 * @return object|null An active zone, or null.
	 */
	private function resolve_active_zone(string $domain): ?object {

		$state = $this->get_zone_state($this->normalize_dns_name($domain));

		if ( ! empty($state['zone_id'])) {
			$zone = $this->get_cloudflare()->get_zone($state['zone_id']);

			if ( ! is_wp_error($zone)) {
				if ($this->is_zone_usable($zone)) {
					return $zone;
				}

				// A stored zone that is still pending must defer publication, not fall through to another zone.
				if ($this->is_zone_in_account($zone) && 'active' !== strtolower((string) ($zone->status ?? ''))) {
					return null;
				}
			}
		}

		return $this->find_best_zone_for_domain($domain);
	}

	/**
	 * Returns the registrable domain (the zone apex) of a domain name.
	 *
	 * Uses the multi-label rules of the Public Suffix List, so example.co.uk
	 * and example.asso.fr are recognized as registrable.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Normalized domain name.
	 * @return string
	 */
	private function get_registrable_domain(string $domain): string {

		$labels = explode('.', $domain);
		$count  = count($labels);
		$keep   = min(2, $count);

		if ($count > 2) {
			$rules = $this->get_public_suffix_rules();

			// Longest candidate first: the longest matching suffix wins.
			for ($length = $count; $length >= 2; $length--) {
				$candidate = implode('.', array_slice($labels, -$length));
				$parent    = implode('.', array_slice($labels, 1 - $length));

				// An exception rule names a registrable domain directly.
				if (isset($rules[ '!' . $candidate ])) {
					$keep = $length;

					break;
				}

				if (isset($rules[ $candidate ]) || isset($rules[ '*.' . $parent ])) {
					$keep = min($count, $length + 1);

					break;
				}
			}
		}

		$registrable = implode('.', array_slice($labels, -$keep));

		/**
		 * Filters the registrable domain used as the Cloudflare zone name.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $registrable The detected registrable domain.
		 * @param string $domain      The mapped domain.
		 */
		return $this->normalize_dns_name((string) apply_filters('wu_cloudflare_registrable_domain', $registrable, $domain));
	}

	/**
	 * Loads the multi-label public suffix rules.
	 *
	 * @since n.e.x.t
	 *
	 * @return array<string, int> Rules as array keys.
	 */
	private function get_public_suffix_rules(): array {

		static $rules = null;

		if (null === $rules) {
			$lines = file(__DIR__ . '/public-suffixes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
			$rules = array_flip($lines ?: []);
		}

		return $rules;
	}

	/**
	 * Whether Cloudflare rejected zone creation because the name already exists.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $error The error returned by the zone creation call.
	 * @return bool
	 */
	private function is_zone_exists_error(\WP_Error $error): bool {

		$message = $error->get_error_message();

		return str_contains($message, '1061') || false !== stripos($message, 'already exists');
	}

	/**
	 * Extracts the nameservers from a zone object.
	 *
	 * @since n.e.x.t
	 *
	 * @param object $zone Cloudflare zone.
	 * @return string[]
	 */
	private function get_zone_name_servers(object $zone): array {

		return array_values(array_filter(array_map('strval', (array) ($zone->name_servers ?? []))));
	}

	/**
	 * Whether a domain belongs to the network's own domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain The domain name.
	 * @return bool
	 */
	private function is_network_domain(string $domain): bool {

		$base = $this->get_subdomain_base_domain();
		$name = $this->normalize_dns_name($domain);

		return '' !== $base && ($name === $base || str_ends_with($name, '.' . $base));
	}

	/**
	 * Whether a domain sits under a domain mapped by another customer.
	 *
	 * All zones share one Cloudflare account, so without this check mapping
	 * login.example.com would publish records in the zone of the customer who
	 * owns example.com.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The domain name.
	 * @param int    $site_id The site the domain is mapped to.
	 * @return bool
	 */
	private function is_claimed_by_other_customer(string $domain, int $site_id): bool {

		$parent = wu_get_parent_domain_of_other_customer($domain, $site_id);

		if ( ! $parent) {
			return false;
		}

		wu_log_add('integration-cloudflare', sprintf('Refused to manage DNS for "%1$s" (site %2$d) because "%3$s" is mapped by another customer.', $domain, $site_id, $parent->get_domain()), LogLevel::WARNING);

		return true;
	}

	/**
	 * Returns the stored onboarding state of a domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Normalized domain name.
	 * @return array
	 */
	private function get_zone_state(string $domain): array {

		$state = get_network_option(null, $this->get_domain_option_name(self::ZONE_STATE_OPTION, $domain), []);

		return is_array($state) ? $state : [];
	}

	/**
	 * Returns the per-domain option name for a state store.
	 *
	 * One option per domain keeps concurrent requests for different domains
	 * from overwriting each other's read-modify-write.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $base   Base option name.
	 * @param string $domain Normalized domain name.
	 * @return string
	 */
	private function get_domain_option_name(string $base, string $domain): string {

		return $base . '_' . md5($domain);
	}

	/**
	 * Stores the onboarding state of a domain and mirrors it to the domain's meta.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Normalized domain name.
	 * @param array  $state  The state.
	 * @return void
	 */
	private function save_zone_state(string $domain, array $state): void {

		update_network_option(null, $this->get_domain_option_name(self::ZONE_STATE_OPTION, $domain), $state);

		$model = wu_get_domain_by_domain($domain);

		if ($model) {
			$model->update_meta('cloudflare_zone_id', $state['zone_id'] ?? '');
			$model->update_meta('cloudflare_zone_status', $state['status'] ?? '');
			$model->update_meta('cloudflare_name_servers', $state['name_servers'] ?? []);

			// Retries ended for a reason other than unchanged nameservers.
			$stalled = ! empty($state['gave_up']) && (empty($state['zone_id']) || 'active' === ($state['status'] ?? ''));

			$model->update_meta('cloudflare_zone_stalled', $stalled ? '1' : '');
		}
	}

	/**
	 * Forgets the onboarding state and deferred records of a domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Normalized domain name.
	 * @return void
	 */
	private function delete_zone_state(string $domain): void {

		foreach ([self::ZONE_STATE_OPTION, self::DEFERRED_RECORDS_OPTION] as $option) {
			delete_network_option(null, $this->get_domain_option_name($option, $domain));
		}
	}

	/**
	 * Keeps DNS records until the domain's zone is active.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The domain name.
	 * @param int    $site_id The site ID.
	 * @param array  $records Raw provider records.
	 * @param string $context Either `transactional` or `domain`.
	 * @return bool
	 */
	private function defer_dns_records(string $domain, int $site_id, array $records, string $context): bool {

		$domain = $this->normalize_dns_name($domain);
		$option = $this->get_domain_option_name(self::DEFERRED_RECORDS_OPTION, $domain);
		$entry  = get_network_option(null, $option, ['batches' => []]);
		$entry  = is_array($entry) ? $entry : ['batches' => []];

		$entry['site_id'] = $site_id;

		$entry['batches'][ md5((string) wp_json_encode([$context, $records])) ] = [
			'context' => $context,
			'records' => array_values($records),
		];

		update_network_option(null, $option, $entry);

		$state = $this->get_zone_state($domain);

		if (empty($state['zone_id'])) {
			// Onboarding failed or has not run yet. Domains that are not mapped wait until they are.
			if (wu_get_domain_by_domain($domain) && ! $this->is_network_domain($domain)) {
				$this->schedule_onboarding_retry($domain, $site_id);
			}

			return true;
		}

		$done = (array) ($state['done'] ?? []);

		// The deferred stage already ran, or its retries ended: reopen it so these records are published too.
		if (in_array('deferred', $done, true) || ('active' === ($state['status'] ?? '') && ! empty($state['gave_up']))) {
			$state['done']     = array_values(array_diff($done, ['deferred']));
			$state['complete'] = false;
			$state['since']    = time();
			$state['attempts'] = 0;

			unset($state['gave_up']);

			$this->save_zone_state($domain, $state);
			$this->schedule_zone_check($domain, (int) ($state['site_id'] ?? $site_id), $state);
		}

		return true;
	}

	/**
	 * Publishes the records that were waiting for the domain's zone to activate.
	 *
	 * A batch is only forgotten once all of its records are in place.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Normalized domain name.
	 * @return bool Whether nothing is left to publish.
	 */
	private function publish_deferred_records(string $domain): bool {

		$option  = $this->get_domain_option_name(self::DEFERRED_RECORDS_OPTION, $domain);
		$entry   = get_network_option(null, $option, []);
		$batches = is_array($entry) ? (array) ($entry['batches'] ?? []) : [];

		if (empty($batches)) {
			return true;
		}

		$zone = $this->resolve_active_zone($domain);

		if ( ! $zone) {
			return false;
		}

		$published = [];

		foreach ($batches as $key => $batch) {
			$context = (string) ($batch['context'] ?? 'domain');
			$types   = 'transactional' === $context ? ['CNAME', 'TXT'] : ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

			if ($this->publish_records_to_zone($zone, $domain, (int) ($entry['site_id'] ?? 0), (array) ($batch['records'] ?? []), $types, $context)) {
				$published[ $key ] = true;
			}
		}

		// Read again: another request may have added a batch in the meantime.
		$entry            = (array) get_network_option(null, $option, []);
		$entry['batches'] = array_diff_key((array) ($entry['batches'] ?? []), $published);

		if (empty($entry['batches'])) {
			delete_network_option(null, $option);

			return true;
		}

		update_network_option(null, $option, $entry);

		return false;
	}

	/**
	 * Lists the hostnames a mapping serves web traffic on.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @return string[]
	 */
	private function get_web_hostnames(string $domain, int $site_id): array {

		$hostnames = [$domain];

		/** This filter is documented in on_add_domain(). */
		$should_add_www = apply_filters(
			'wu_cloudflare_should_add_www',
			\WP_Ultimo\Managers\Domain_Manager::get_instance()->should_create_www_subdomain($domain),
			$domain,
			$site_id
		);

		if ( ! str_starts_with($domain, 'www.') && $should_add_www) {
			$hostnames[] = 'www.' . $domain;
		}

		return $hostnames;
	}

	/**
	 * Returns the host that mapped domains must point at.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @return string An IP address or hostname.
	 */
	private function get_web_target(string $domain, int $site_id): string {

		global $current_site;

		$target = trim((string) wu_get_setting('domain_mapping_dns_target', ''));

		if ('' === $target) {
			$target = (string) ($current_site->domain ?? '');
		}

		/**
		 * Filters the DNS target of the web records published for a mapped domain.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $target  IP address or hostname.
		 * @param string $domain  The mapped domain.
		 * @param int    $site_id The site ID.
		 */
		return $this->normalize_dns_name((string) apply_filters('wu_cloudflare_web_record_target', $target, $domain, $site_id));
	}

	/**
	 * Publishes the records that send the mapped hostnames to the network.
	 *
	 * In a zone that already existed, a hostname that already has an address
	 * record is left alone, so a customer's working setup is never replaced.
	 * In a zone created for the mapping, imported records at the mapped hostnames
	 * are replaced.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @param string $zone_id The Cloudflare zone ID.
	 * @param bool   $replace Whether existing records at the mapped hostnames may be replaced.
	 * @return bool Whether every hostname is in place.
	 */
	private function publish_web_records(string $domain, int $site_id, string $zone_id, bool $replace): bool {

		$target = $this->get_web_target($domain, $site_id);

		if ('' === $target) {
			wu_log_add('integration-cloudflare', sprintf('Could not publish web records for "%s": no DNS target is available.', $domain), LogLevel::ERROR);

			return false;
		}

		if (false !== filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$type = 'AAAA';
		} elseif (false !== filter_var($target, FILTER_VALIDATE_IP)) {
			$type = 'A';
		} else {
			$type = 'CNAME';
		}

		$all_published = true;

		foreach ($this->get_web_hostnames($domain, $site_id) as $hostname) {
			/**
			 * Filters whether a web record published for a mapped domain is proxied by Cloudflare.
			 *
			 * DNS-only by default so the mapping can be verified through DNS.
			 *
			 * @since n.e.x.t
			 *
			 * @param bool   $proxied  Whether to proxy the record.
			 * @param string $hostname The hostname of the record.
			 * @param int    $site_id  The site ID.
			 */
			$proxied = (bool) apply_filters('wu_cloudflare_proxy_web_records', false, $hostname, $site_id);

			if ( ! $this->upsert_web_record($zone_id, $hostname, $type, $target, $proxied, $replace, $domain)) {
				$all_published = false;
			}
		}

		return $all_published;
	}

	/**
	 * Creates the web record of one hostname.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id  The Cloudflare zone ID.
	 * @param string $hostname The hostname.
	 * @param string $type     A, AAAA or CNAME.
	 * @param string $target   Record content.
	 * @param bool   $proxied  Whether to proxy the record.
	 * @param bool   $replace  Whether other address records at the hostname may be removed.
	 * @param string $domain   The mapped domain, for logging.
	 * @return bool
	 */
	private function upsert_web_record(string $zone_id, string $hostname, string $type, string $target, bool $proxied, bool $replace, string $domain): bool {

		$existing = [];

		foreach (['A', 'AAAA', 'CNAME'] as $existing_type) {
			$records = $this->get_cloudflare_dns_records($zone_id, $hostname, $existing_type);

			if (is_wp_error($records)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to look up web record "%1$s" for "%2$s". Reason: %3$s', $hostname, $domain, $records->get_error_message()), LogLevel::ERROR);

				return false;
			}

			$existing = array_merge($existing, $records);
		}

		$wanted    = $this->normalize_record_content($type, $target);
		$matching  = null;
		$conflicts = [];

		foreach ($existing as $existing_record) {
			$existing_type    = (string) ($existing_record->type ?? '');
			$existing_content = $this->normalize_record_content($type, (string) $existing_record->content);

			if (null === $matching && $type === $existing_type && $wanted === $existing_content) {
				$matching = $existing_record;
			} else {
				$conflicts[] = $existing_record;
			}
		}

		if ($existing && ! $replace) {
			wu_log_add(
				'integration-cloudflare',
				$matching
					? sprintf('Skipped web record "%s" because it already points at the network.', $hostname)
					: sprintf('Kept the existing record at "%s" because its zone was not created for this mapping.', $hostname),
				$matching ? LogLevel::INFO : LogLevel::WARNING
			);

			return true;
		}

		if ($conflicts && ! $this->preserve_mail_host($zone_id, $hostname, $conflicts, $domain)) {
			return false;
		}

		foreach ($conflicts as $conflict) {
			$deleted = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/{$conflict->id}", 'DELETE');

			if (is_wp_error($deleted)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to replace the record at "%1$s". Reason: %2$s', $hostname, $deleted->get_error_message()), LogLevel::ERROR);

				return false;
			}
		}

		if ($matching) {
			if ((bool) ($matching->proxied ?? false) === $proxied) {
				return true;
			}

			$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/{$matching->id}", 'PATCH', ['proxied' => $proxied]);

			if (is_wp_error($result)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to change the proxy status of "%1$s". Reason: %2$s', $hostname, $result->get_error_message()), LogLevel::ERROR);

				return false;
			}

			return true;
		}

		return $this->create_dns_record(
			$zone_id,
			[
				'type'    => $type,
				'name'    => $hostname,
				'value'   => $target,
				'proxied' => $proxied,
				'purpose' => 'web',
			],
			$target,
			$domain
		);
	}

	/**
	 * Keeps mail working when a web hostname that is about to be replaced is also the mail server.
	 *
	 * Many hosts deliver mail to the domain itself (example.com MX example.com).
	 * Pointing that hostname at the network would send the mail there too, so
	 * its old addresses are copied to mail-origin.{hostname} and the MX records
	 * are pointed at that name.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id  The Cloudflare zone ID.
	 * @param string $hostname The web hostname.
	 * @param array  $records  The address records about to be removed.
	 * @param string $domain   The mapped domain, for logging.
	 * @return bool False when a Cloudflare request failed; nothing may be removed then.
	 */
	private function preserve_mail_host(string $zone_id, string $hostname, array $records, string $domain): bool {

		$mx_records = $this->get_cloudflare_dns_records($zone_id, '', 'MX');

		if (is_wp_error($mx_records)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to look up the mail servers of "%1$s". Reason: %2$s', $domain, $mx_records->get_error_message()), LogLevel::ERROR);

			return false;
		}

		$mx_records = array_filter($mx_records, fn($record) => $this->normalize_dns_name((string) $record->content) === $hostname);

		if ( ! $mx_records) {
			return true;
		}

		$mail_host = 'mail-origin.' . $hostname;

		foreach ($records as $record) {
			$copied = $this->upsert_dns_record(
				$zone_id,
				[
					'type'   => (string) $record->type,
					'name'   => $mail_host,
					'value'  => (string) $record->content,
					'append' => true,
				],
				$domain
			);

			if ( ! $copied) {
				return false;
			}
		}

		foreach ($mx_records as $mx_record) {
			$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/{$mx_record->id}", 'PATCH', ['content' => $mail_host]);

			if (is_wp_error($result)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to keep the mail server of "%1$s". Reason: %2$s', $domain, $result->get_error_message()), LogLevel::ERROR);

				return false;
			}
		}

		wu_log_add('integration-cloudflare', sprintf('Moved the mail server of "%1$s" from "%2$s" to "%3$s" so mail keeps going to the old host.', $domain, $hostname, $mail_host));

		return true;
	}

	/**
	 * Turns off proxying on every imported record except the mapped web hostnames.
	 *
	 * A new zone imports the old host's records and proxies every A/AAAA/CNAME,
	 * including the MX target, autodiscover and mail-provider CNAMEs. The proxy
	 * only carries web traffic, so those would stop working. Only zones this
	 * integration created are swept.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id The Cloudflare zone ID.
	 * @param string $domain  The mapped domain.
	 * @param int    $site_id The site ID.
	 * @return bool Whether the sweep finished without errors.
	 */
	private function sanitize_imported_records(string $zone_id, string $domain, int $site_id): bool {

		$keep    = array_map([$this, 'normalize_dns_name'], $this->get_web_hostnames($domain, $site_id));
		$proxied = [];
		$page    = 1;

		// Collect first: switching records off while paging would shift the pages.
		do {
			$response = $this->get_cloudflare()->cloudflare_api_call(
				"client/v4/zones/$zone_id/dns_records",
				'GET',
				[
					'proxied'  => 'true',
					'per_page' => 100,
					'page'     => $page,
				]
			);

			if (is_wp_error($response)) {
				wu_log_add('integration-cloudflare', sprintf('Could not list imported records of "%1$s". Reason: %2$s', $domain, $response->get_error_message()), LogLevel::WARNING);

				return false;
			}

			$proxied = array_merge($proxied, (array) ($response->result ?? []));

			++$page;
		} while ($page <= (int) ($response->result_info->total_pages ?? 1) && $page <= 20);

		$success = true;

		foreach ($proxied as $record) {
			if (empty($record->proxied) || in_array($this->normalize_dns_name((string) ($record->name ?? '')), $keep, true)) {
				continue;
			}

			$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/{$record->id}", 'PATCH', ['proxied' => false]);

			if (is_wp_error($result)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to set "%1$s" to DNS only. Reason: %2$s', $record->name ?? '', $result->get_error_message()), LogLevel::WARNING);

				$success = false;

				continue;
			}

			wu_log_add('integration-cloudflare', sprintf('Set imported record "%1$s" (%2$s) to DNS only.', $record->name ?? '', $record->type ?? ''));
		}

		return $success;
	}

	/**
	 * Re-runs the domain mapping check once the DNS is in place.
	 *
	 * A domain that failed its DNS check while the customer was still changing
	 * nameservers is put back to its checking stage.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain The mapped domain.
	 * @return void
	 */
	private function trigger_domain_recheck(string $domain): void {

		$model = wu_get_domain_by_domain($domain);

		if ( ! $model) {
			return;
		}

		$stage = $model->get_stage();

		if (in_array($stage, [Domain_Stage::DONE, Domain_Stage::DONE_WITHOUT_SSL], true)) {
			return;
		}

		if (Domain_Stage::FAILED === $stage) {
			$model->set_stage(Domain_Stage::CHECKING_DNS);
			$model->save();
		} elseif (Domain_Stage::SSL_FAILED === $stage) {
			$model->set_stage(Domain_Stage::CHECKING_SSL);
			$model->save();
		}

		// Replace a check that is already waiting instead of running two chains side by side.
		$waiting = wu_get_scheduled_actions(
			[
				'hook'                  => 'wu_async_process_domain_stage',
				'args'                  => ['domain_id' => $model->get_id()],
				'partial_args_matching' => 'like',
				'status'                => \ActionScheduler_Store::STATUS_PENDING,
				'per_page'              => -1,
			]
		);

		foreach ($waiting as $action) {
			$args = $action->get_args();

			// The partial match is textual, so ID 5 also finds ID 55.
			if ((int) ($args['domain_id'] ?? 0) === (int) $model->get_id()) {
				wu_unschedule_all_actions('wu_async_process_domain_stage', $args, $action->get_group());
			}
		}

		wu_enqueue_async_action(
			'wu_async_process_domain_stage',
			[
				'domain_id' => $model->get_id(),
				'tries'     => 0,
			],
			'domain'
		);
	}

	/**
	 * Removes the web records this integration created for a mapped domain.
	 *
	 * The zone itself is never deleted: the customer's other DNS records live
	 * in it. Only records carrying this integration's comment are removed.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  The removed domain.
	 * @param int    $site_id The site ID.
	 * @return void
	 */
	private function cleanup_domain_onboarding(string $domain, int $site_id): void {

		$domain = $this->normalize_dns_name($domain);
		$state  = $this->get_zone_state($domain);

		foreach (array_unique([$site_id, (int) ($state['site_id'] ?? $site_id)]) as $scheduled_site_id) {
			wu_unschedule_all_actions(self::ZONE_CHECK_HOOK, [$domain, $scheduled_site_id], 'domain');
		}

		// The Account ID may have been cleared since: an onboarded domain still has to be cleaned up.
		if ( ! $state && ! $this->get_cloudflare()->is_zone_onboarding_enabled()) {
			$this->delete_zone_state($domain);

			return;
		}

		$zone = $this->resolve_active_zone($domain);

		if ($zone) {
			$hostnames = [$domain];

			// Keep the www record when www is mapped as its own domain.
			if ( ! str_starts_with($domain, 'www.') && empty(
				wu_get_domains(
				[
					'domain' => 'www.' . $domain,
					'active' => 1,
					'number' => 1,
				]
				)
				)) {
				$hostnames[] = 'www.' . $domain;
			}

			foreach ($hostnames as $hostname) {
				$this->delete_owned_web_records((string) $zone->id, $hostname);
			}
		}

		$this->delete_zone_state($domain);
	}

	/**
	 * Deletes the web records at a hostname that this integration created.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id  The Cloudflare zone ID.
	 * @param string $hostname The hostname.
	 * @return void
	 */
	private function delete_owned_web_records(string $zone_id, string $hostname): void {

		$response = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/", 'GET', ['name' => $hostname]);

		if (is_wp_error($response)) {
			wu_log_add('integration-cloudflare', sprintf('Failed to look up records at "%1$s". Reason: %2$s', $hostname, $response->get_error_message()), LogLevel::ERROR);

			return;
		}

		foreach ((array) ($response->result ?? []) as $record) {
			if ( ! str_starts_with((string) ($record->comment ?? ''), self::RECORD_COMMENT_PREFIX . 'web')) {
				continue;
			}

			$result = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/{$record->id}", 'DELETE');

			if (is_wp_error($result)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to delete record "%1$s" (%2$s). Reason: %3$s', $hostname, $record->type ?? '', $result->get_error_message()), LogLevel::ERROR);

				continue;
			}

			wu_log_add('integration-cloudflare', sprintf('Deleted web record "%1$s" (%2$s) from Cloudflare.', $hostname, $record->type ?? ''));
		}
	}

	/**
	 * Shows the customer which nameservers to switch to while the zone is pending.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Domain $domain The domain being rendered.
	 * @return void
	 */
	public function render_zone_notice($domain): void {

		if ( ! is_object($domain) || ! method_exists($domain, 'get_meta')) {
			return;
		}

		$status  = (string) $domain->get_meta('cloudflare_zone_status', '');
		$stalled = (bool) $domain->get_meta('cloudflare_zone_stalled', '');

		if ( ! $stalled && ('' === $status || 'active' === $status)) {
			return;
		}

		$name_servers = array_filter((array) $domain->get_meta('cloudflare_name_servers', []));

		if ($stalled) {
			$message      = __('We could not finish setting up the DNS records for this domain. Please contact support.', 'ultimate-multisite');
			$status_label = __('Setup incomplete', 'ultimate-multisite');
		} elseif ('expired' === $status || ! $name_servers) {
			$message      = __('We could not detect a nameserver change for this domain. Remove and add the domain again to restart the check.', 'ultimate-multisite');
			$status_label = __('Stopped checking', 'ultimate-multisite');
		} else {
			$codes = array_map(fn($name_server) => '<code>' . esc_html((string) $name_server) . '</code>', $name_servers);

			// translators: %s is a list of nameservers.
			$message      = sprintf(__('Change your nameservers to %s at your domain registrar. This domain connects automatically once the change is detected.', 'ultimate-multisite'), wp_sprintf('%l', $codes));
			$status_label = __('Waiting for nameservers', 'ultimate-multisite');
		}

		printf(
			'<div class="wu-mt-2 wu-p-2 wu-rounded wu-text-xs wu-bg-yellow-100 wu-text-yellow-800">%1$s <strong>%2$s: %3$s</strong></div>',
			wp_kses($message, ['code' => []]),
			esc_html__('Status', 'ultimate-multisite'),
			esc_html($status_label)
		);
	}

	/**
	 * Handles adding a custom domain: zone onboarding and Cloudflare for SaaS Custom Hostnames.
	 *
	 * When an Account ID is configured, the domain's zone is created (or reused)
	 * in that account first; see ensure_zone().
	 *
	 * When a SaaS Zone ID is configured, registers the domain as a Custom Hostname
	 * in that zone so Cloudflare can provision an SSL certificate automatically.
	 * Falls back silently when the SaaS Zone ID is not set.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain  The domain name being mapped.
	 * @param int    $site_id The site ID receiving the mapping.
	 * @return void
	 */
	public function on_add_domain(string $domain, int $site_id): void {

		$this->maybe_onboard_zone($domain, $site_id);

		$saas_zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_SAAS_ZONE_ID');

		if ( ! $saas_zone_id) {
			return;
		}

		$hostnames = [$domain];

		$should_add_www = apply_filters(
			'wu_cloudflare_should_add_www',
			\WP_Ultimo\Managers\Domain_Manager::get_instance()->should_create_www_subdomain($domain),
			$domain,
			$site_id
		);

		if ( ! str_starts_with($domain, 'www.') && $should_add_www) {
			$hostnames[] = 'www.' . $domain;
		}

		foreach ($hostnames as $hostname) {
			/**
			 * Filters the Custom Hostname payload. Runs once per hostname (apex and www.).
			 *
			 * @param array  $data     The payload.
			 * @param string $hostname The hostname being registered.
			 * @param int    $site_id  The site ID.
			 */
			$data = apply_filters(
				'wu_cloudflare_custom_hostname_data',
				[
					'hostname' => $hostname,
					'ssl'      => [
						'method' => 'http',
						'type'   => 'dv',
					],
				],
				$hostname,
				$site_id
			);

			$result = $this->get_cloudflare()->cloudflare_api_call(
				"client/v4/zones/$saas_zone_id/custom_hostnames",
				'POST',
				$data
			);

			if (is_wp_error($result)) {
				wu_log_add(
					'integration-cloudflare',
					sprintf('Failed to create Custom Hostname for "%s". Reason: %s', $hostname, $result->get_error_message()),
					LogLevel::ERROR
				);

				continue;
			}

			wu_log_add('integration-cloudflare', sprintf('Created Custom Hostname for "%s" in Cloudflare SaaS zone.', $hostname));
		}
	}

	/**
	 * Handles removing a custom domain from the Cloudflare for SaaS Custom Hostnames API.
	 *
	 * Looks up the Custom Hostname by hostname and deletes it from the SaaS zone.
	 * Falls back silently when the SaaS Zone ID is not set.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain  The domain name being removed.
	 * @param int    $site_id The site ID. Required by Domain_Mapping_Capability interface but unused here.
	 *                        Unlike on_add_domain, no filter hook is applied before deletion.
	 * @return void
	 */
	public function on_remove_domain(string $domain, int $site_id): void {

		$this->cleanup_domain_onboarding($domain, $site_id);

		$saas_zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_SAAS_ZONE_ID');

		if ( ! $saas_zone_id) {
			return;
		}

		$this->delete_custom_hostname($saas_zone_id, $domain, true);

		if ( ! str_starts_with($domain, 'www.')) {
			$www_domain      = 'www.' . $domain;
			$active_mappings = wu_get_domains(
				[
					'domain' => $www_domain,
					'active' => 1,
					'number' => 1,
				]
			);

			if (empty($active_mappings)) {
				$this->delete_custom_hostname($saas_zone_id, $www_domain, false);
			}
		}
	}

	/**
	 * Looks up and deletes one Custom Hostname from the SaaS zone.
	 *
	 * @since 2.5.0
	 *
	 * @param string $saas_zone_id   The SaaS zone ID.
	 * @param string $hostname       The hostname to delete.
	 * @param bool   $warn_if_absent Whether a missing hostname is logged as a warning.
	 * @return void
	 */
	private function delete_custom_hostname(string $saas_zone_id, string $hostname, bool $warn_if_absent): void {

		// Look up the Custom Hostname ID by hostname value.
		$list_result = $this->get_cloudflare()->cloudflare_api_call(
			"client/v4/zones/$saas_zone_id/custom_hostnames",
			'GET',
			['hostname' => $hostname]
		);

		if (is_wp_error($list_result)) {
			wu_log_add(
				'integration-cloudflare',
				sprintf('Failed to look up Custom Hostname for "%s". Reason: %s', $hostname, $list_result->get_error_message()),
				LogLevel::ERROR
			);

			return;
		}

		if (empty($list_result->result)) {
			wu_log_add(
				'integration-cloudflare',
				sprintf('Could not find Custom Hostname for "%s" to delete. Skipping.', $hostname),
				$warn_if_absent ? LogLevel::WARNING : LogLevel::INFO
			);

			return;
		}

		$custom_hostname_id = $list_result->result[0]->id;

		$delete_result = $this->get_cloudflare()->cloudflare_api_call(
			"client/v4/zones/$saas_zone_id/custom_hostnames/$custom_hostname_id",
			'DELETE'
		);

		if (is_wp_error($delete_result)) {
			wu_log_add(
				'integration-cloudflare',
				sprintf('Failed to delete Custom Hostname for "%s". Reason: %s', $hostname, $delete_result->get_error_message()),
				LogLevel::ERROR
			);

			return;
		}

		wu_log_add('integration-cloudflare', sprintf('Deleted Custom Hostname for "%s" from Cloudflare SaaS zone.', $hostname));
	}

	/**
	 * Handles adding a subdomain to Cloudflare.
	 *
	 * Adds a proxied CNAME record to the configured Cloudflare zone.
	 *
	 * @since 2.5.0
	 *
	 * @param string $subdomain The subdomain.
	 * @param int    $site_id   The site ID.
	 * @return void
	 */
	public function on_add_subdomain(string $subdomain, int $site_id): void {

		$zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_ZONE_ID');

		if ( ! $zone_id) {
			return;
		}

		$base_domain = $this->get_subdomain_base_domain();

		$subdomain = $this->get_subdomain_record_name($subdomain, $base_domain);

		if ( ! $subdomain) {
			return;
		}

		$full_domain    = $subdomain . '.' . $base_domain;
		$should_add_www = apply_filters(
			'wu_cloudflare_should_add_www',
			\WP_Ultimo\Managers\Domain_Manager::get_instance()->should_create_www_subdomain($full_domain),
			$subdomain,
			$site_id
		);

		$domains_to_send = [$subdomain];

		if ( ! str_starts_with($subdomain, 'www.') && $should_add_www) {
			$domains_to_send[] = 'www.' . $subdomain;
		}

		foreach ($domains_to_send as $subdomain) {
			$should_proxy = apply_filters('wu_cloudflare_should_proxy', true, $subdomain, $site_id);

			$data = apply_filters(
				'wu_cloudflare_on_add_domain_data',
				[
					'type'    => 'CNAME',
					'name'    => $subdomain,
					'content' => '@',
					'proxied' => $should_proxy,
					'ttl'     => 1,
				],
				$subdomain,
				$site_id
			);

			$results = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/", 'POST', $data);

			if (is_wp_error($results)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to add subdomain "%s" to Cloudflare. Reason: %s', $subdomain, $results->get_error_message()), LogLevel::ERROR);

				return;
			}

			wu_log_add('integration-cloudflare', sprintf('Added sub-domain "%s" to Cloudflare.', $subdomain));
		}
	}

	/**
	 * Handles removing a subdomain from Cloudflare.
	 *
	 * Finds and deletes the CNAME record from the configured Cloudflare zone.
	 *
	 * @since 2.5.0
	 *
	 * @param string $subdomain The subdomain.
	 * @param int    $site_id   The site ID.
	 * @return void
	 */
	public function on_remove_subdomain(string $subdomain, int $site_id): void {

		$zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_ZONE_ID');

		if ( ! $zone_id) {
			return;
		}

		$base_domain = $this->get_subdomain_base_domain();

		$original_subdomain = strtolower(rtrim($subdomain, '.'));

		$subdomain = $this->get_subdomain_record_name($subdomain, $base_domain);

		if ( ! $subdomain) {
			return;
		}

		$domains_to_remove = [
			$original_subdomain,
			'www.' . $original_subdomain,
		];

		foreach ($domains_to_remove as $original_subdomain) {
			$dns_entries = $this->get_cloudflare()->cloudflare_api_call(
				"client/v4/zones/$zone_id/dns_records/",
				'GET',
				[
					'name' => $original_subdomain,
					'type' => 'CNAME',
				]
			);

			if (is_wp_error($dns_entries) || ! $dns_entries->result) {
				return;
			}

			$dns_entry_to_remove = $dns_entries->result[0];

			$results = $this->get_cloudflare()->cloudflare_api_call("client/v4/zones/$zone_id/dns_records/$dns_entry_to_remove->id", 'DELETE');

			if (is_wp_error($results)) {
				wu_log_add('integration-cloudflare', sprintf('Failed to remove subdomain "%s" from Cloudflare. Reason: %s', $subdomain, $results->get_error_message()), LogLevel::ERROR);

				return;
			}

			wu_log_add('integration-cloudflare', sprintf('Removed sub-domain "%s" from Cloudflare.', $subdomain));
		}
	}

	/**
	 * Returns the domain that network subdomain sites are created under.
	 *
	 * A network whose main site is www.example.com creates subdomain sites
	 * as sub.example.com, so the leading "www." is dropped before matching.
	 *
	 * @since 2.21.0
	 *
	 * @return string
	 */
	private function get_subdomain_base_domain(): string {

		global $current_site;

		$domain = strtolower((string) ($current_site->domain ?? ''));

		return str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
	}

	/**
	 * Returns the record name of a network subdomain relative to the base domain.
	 *
	 * Only a domain that ends in ".{base domain}" qualifies, and only that
	 * terminal suffix is removed, so "notexample.com" or
	 * "shop.example.commerce.example.com" never yield a wrong record name.
	 *
	 * @since 2.21.0
	 *
	 * @param string $subdomain   The full subdomain.
	 * @param string $base_domain The base domain, from get_subdomain_base_domain().
	 * @return string The relative record name, or an empty string when it does not apply.
	 */
	private function get_subdomain_record_name(string $subdomain, string $base_domain): string {

		$subdomain = strtolower(rtrim($subdomain, '.'));
		$suffix    = '.' . $base_domain;

		if ('' === $base_domain || ! str_ends_with($subdomain, $suffix)) {
			return '';
		}

		return substr($subdomain, 0, -strlen($suffix));
	}

	/**
	 * Adds Cloudflare DNS entries to the comparison table.
	 *
	 * @since 2.5.0
	 *
	 * @param array  $dns_records List of current DNS records.
	 * @param string $domain      The domain name.
	 * @return array
	 */
	public function add_cloudflare_dns_entries(array $dns_records, string $domain): array {

		$zone_ids = [];

		$default_zone_id = $this->get_cloudflare()->get_credential('WU_CLOUDFLARE_ZONE_ID') ?: false;

		if ($default_zone_id) {
			$zone_ids[] = $default_zone_id;
		}

		$cloudflare_zones = $this->get_cloudflare()->cloudflare_api_call(
			'client/v4/zones',
			'GET',
			[
				'name'   => $domain,
				'status' => 'active',
			]
		);

		if ( ! is_wp_error($cloudflare_zones)) {
			foreach ($cloudflare_zones->result as $zone) {
				$zone_ids[] = $zone->id;
			}
		}

		foreach ($zone_ids as $zone_id) {
			$dns_entries = $this->get_cloudflare()->cloudflare_api_call(
				"client/v4/zones/$zone_id/dns_records/",
				'GET',
				[
					'name'  => $domain,
					'match' => 'any',
					'type'  => 'A,AAAA,CNAME',
				]
			);

			if (is_wp_error($dns_entries) || empty($dns_entries->result)) {
				continue;
			}

			$proxied_tag = sprintf(
				'<span class="wu-bg-orange-500 wu-text-white wu-p-1 wu-rounded wu-text-3xs wu-uppercase wu-ml-2 wu-font-bold" role="tooltip" aria-label="%s">%s</span>',
				__('Proxied', 'ultimate-multisite'),
				__('Cloudflare', 'ultimate-multisite')
			);

			$not_proxied_tag = sprintf(
				'<span class="wu-bg-gray-700 wu-text-white wu-p-1 wu-rounded wu-text-3xs wu-uppercase wu-ml-2 wu-font-bold" role="tooltip" aria-label="%s">%s</span>',
				__('Not Proxied', 'ultimate-multisite'),
				__('Cloudflare', 'ultimate-multisite')
			);

			foreach ($dns_entries->result as $entry) {
				$dns_records[] = [
					'ttl'  => $entry->ttl,
					'data' => $entry->content,
					'type' => $entry->type,
					'host' => $entry->name,
					'tag'  => $entry->proxied ? $proxied_tag : $not_proxied_tag,
				];
			}
		}

		return $dns_records;
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection() {

		return $this->get_cloudflare()->test_connection();
	}
}
