<?php
/**
 * Oracle OCI Transactional Email Capability.
 *
 * Implements the Transactional_Email_Capability interface using Oracle Cloud
 * Infrastructure Email Delivery management APIs.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Providers
 * @since 2.5.0
 */

namespace WP_Ultimo\Integrations\Providers\OCI_Email;

use Psr\Log\LogLevel;
use WP_Ultimo\Integrations\Base_Capability_Module;
use WP_Ultimo\Integrations\Capabilities\Transactional_Email_Capability;
use WP_Ultimo\Models\Domain;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Oracle OCI transactional email capability module.
 *
 * @since 2.5.0
 */
class OCI_Email_Transactional_Email extends Base_Capability_Module implements Transactional_Email_Capability {

	/**
	 * WP-Cron hook that polls non-terminal senders.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	public const POLL_HOOK = 'wu_oci_poll_transactional_senders';

	/**
	 * Seconds between sender polls while any sender is not terminal.
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	private const POLL_INTERVAL = 600;

	/**
	 * Seconds after which a poll lock is considered stale.
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	private const LOCK_TTL = 300;

	/**
	 * Maximum senders processed in one poll run.
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	private const POLL_BATCH = 25;

	/**
	 * Domains inspected per backfill run.
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	private const BACKFILL_BATCH = 10;

	/**
	 * Network option holding the poll lock timestamp.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	private const LOCK_OPTION = 'wu_oci_sender_poll_lock';

	/**
	 * Network option set once existing domains were imported.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	private const BACKFILL_DONE_OPTION = 'wu_oci_sender_backfill_done';

	/**
	 * Network option with the number of domains already inspected by the backfill.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	private const BACKFILL_OFFSET_OPTION = 'wu_oci_sender_backfill_offset';

	/**
	 * Per-run cache of OCI domain-level state, keyed by domain name.
	 *
	 * @since n.e.x.t
	 * @var array<string, array|\WP_Error>
	 */
	private $domain_state_cache = [];

	/**
	 * {@inheritdoc}
	 */
	public function get_capability_id(): string {

		return 'transactional-email';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title(): string {

		return __('Transactional Email', 'ultimate-multisite');
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_explainer_lines(): array {

		return [
			'will'     => [
				'domain_verify'      => __('Create or locate OCI Email Delivery domains when a new domain is added to the network', 'ultimate-multisite'),
				'dkim_records'       => __('Request DKIM for verified domains and return the DNS records required by OCI', 'ultimate-multisite'),
				'authentication_dns' => __('Return SPF and DMARC records alongside OCI DKIM records so DNS automation can publish a complete authentication set', 'ultimate-multisite'),
			],
			'will_not' => [
				'mailbox_provision' => __('Provision mailboxes or IMAP/POP3 accounts (use the Email Selling capability for that)', 'ultimate-multisite'),
				'dns_auto_create'   => __('Automatically create DNS records unless a supported DNS provider capability is configured to consume the returned records', 'ultimate-multisite'),
				'smtp_credentials'  => __('Create OCI SMTP credentials; those remain managed in OCI IAM for the sending user', 'ultimate-multisite'),
			],
		];
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_hooks(): void {

		add_action('wu_domain_added', [$this, 'on_domain_added'], 10, 2);
		add_action('wu_domain_removed', [$this, 'on_domain_removed'], 10, 2);
		add_action('wu_settings_transactional_email', [$this, 'register_transactional_email_settings']);

		// Run-time, per-domain sender management.
		add_filter('wu_transactional_senders_enabled', '__return_true');
		add_filter('wu_transactional_sender_limit', [$this, 'filter_sender_limit']);
		add_filter('wu_transactional_sender_suggested_local_part', [$this, 'filter_suggested_local_part']);
		add_action('wu_transactional_sender_requested', [$this, 'on_sender_requested'], 10, 3);
		add_action('wu_transactional_sender_status_changed', [$this, 'on_sender_status_changed'], 10, 4);
		add_action('wu_domain_post_save', [$this, 'on_domain_saved'], 10, 3);
		add_action('wu_domain_pre_delete', [$this, 'on_domain_pre_delete']);
		add_action(self::POLL_HOOK, [$this, 'poll_senders']);
		add_action('admin_init', [$this, 'maybe_schedule_poll']);
	}

	/**
	 * Applies the per-site sender limit configured for this integration.
	 *
	 * @since n.e.x.t
	 * @return int
	 */
	public function filter_sender_limit(): int {

		return $this->get_oci()->get_max_senders_per_site();
	}

	/**
	 * Uses the configured default local part as the suggestion for new senders.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function filter_suggested_local_part(): string {

		return $this->get_oci()->get_approved_sender_local_part();
	}

	/**
	 * Registers a status field in the Transactional Email Delivery settings section.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function register_transactional_email_settings(): void {

		$region = $this->get_oci()->get_region();

		wu_register_settings_field(
			'emails',
			'oracle_oci_active_region',
			[
				'title' => __('Oracle OCI Email Delivery Active Region', 'ultimate-multisite'),
				'desc'  => sprintf(
					/* translators: %s is the OCI region identifier, e.g. eu-zurich-1. */
					__('Outbound email domain verification is currently managed through Oracle OCI Email Delivery in the <strong>%s</strong> region.', 'ultimate-multisite'),
					esc_html($region)
				),
				'type'  => 'note',
			]
		);
	}

	/**
	 * Gets the parent OCI_Email_Integration for API calls.
	 *
	 * @since 2.5.0
	 * @return OCI_Email_Integration
	 */
	private function get_oci(): OCI_Email_Integration {

		/** @var OCI_Email_Integration */
		return $this->get_integration();
	}

	/**
	 * Handles the wu_domain_added action.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain  The domain name that was added.
	 * @param int    $site_id The site ID the domain was added to.
	 * @return void
	 */
	public function on_domain_added(string $domain, int $site_id): void {

		$result = $this->verify_domain($domain);

		if ( ! $result['success']) {
			wu_log_add(
				'integration-oracle-oci',
				sprintf(
					'Failed to initiate OCI Email Delivery domain verification for "%s". Reason: %s',
					$domain,
					$result['message'] ?? __('Unknown error', 'ultimate-multisite')
				),
				LogLevel::ERROR
			);

			return;
		}

		wu_log_add('integration-oracle-oci', sprintf('Initiated OCI Email Delivery domain verification for "%s".', $domain));

		/**
		 * Fires after OCI domain verification has been initiated.
		 *
		 * @since 2.5.0
		 *
		 * @param string $domain      The domain name.
		 * @param int    $site_id     The site ID.
		 * @param array  $dns_records The DNS records that must be added to complete verification.
		 */
		do_action('wu_domain_verification_initiated', $domain, $site_id, $result['dns_records'] ?? []);

		/**
		 * Fires after OCI domain verification has been initiated.
		 *
		 * @since 2.5.0
		 * @deprecated 2.5.1 Use wu_domain_verification_initiated instead.
		 *
		 * @param string $domain      The domain name.
		 * @param int    $site_id     The site ID.
		 * @param array  $dns_records The DNS records that must be added to complete verification.
		 */
		do_action_deprecated(
			'wu_domain_verified',
			[$domain, $site_id, $result['dns_records'] ?? []],
			'2.5.1',
			'wu_domain_verification_initiated'
		);

		$this->register_initial_sender($domain, $site_id, (string) ($result['approved_sender'] ?? ''));
	}

	/**
	 * Records the approved sender created by verify_domain() as the site's first sender.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name The domain name.
	 * @param int    $site_id     The site ID.
	 * @param string $address     The approved sender address.
	 * @return void
	 */
	private function register_initial_sender(string $domain_name, int $site_id, string $address): void {

		$domain  = wu_get_domain_by_domain($domain_name);
		$address = strtolower($address);

		// When the domain row is not readable yet, the backfill picks the sender up later.
		if ( ! $domain || '' === $address || (int) $domain->get_blog_id() !== $site_id) {
			return;
		}

		$existing = wu_get_domain_transactional_senders($domain);

		if (isset($existing[ $address ]) && 'removed' !== ($existing[ $address ]['status'] ?? '')) {
			$this->schedule_poll();

			return;
		}

		$record = wu_register_transactional_sender_record($domain, $address, 'pending_dns', ! $this->site_has_default_sender($site_id));

		if (is_wp_error($record)) {
			wu_log_add('integration-oracle-oci', sprintf('Could not record approved sender "%s": %s', $address, $record->get_error_message()), LogLevel::ERROR);
		}
	}

	/**
	 * Checks whether a site already has a default sender flagged.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $site_id The site ID.
	 * @return bool
	 */
	private function site_has_default_sender(int $site_id): bool {

		foreach (wu_get_site_transactional_senders($site_id) as $record) {
			if ( ! empty($record['default'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Handles the wu_domain_removed action.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain  The domain name that was removed.
	 * @param int    $site_id The site ID the domain was removed from.
	 * @return void
	 */
	public function on_domain_removed(string $domain, int $site_id): void {

		$should_delete = apply_filters('wu_oci_delete_email_domain_on_domain_removed', false, $domain, $site_id);

		if ( ! $should_delete) {
			return;
		}

		$domain_record = $this->get_email_domain($domain);

		if (is_wp_error($domain_record)) {
			wu_log_add('integration-oracle-oci', sprintf('Failed to locate OCI email domain for "%s". Reason: %s', $domain, $domain_record->get_error_message()), LogLevel::ERROR);

			return;
		}

		$domain_id = $domain_record['id'] ?? '';

		if ( ! $domain_id) {
			return;
		}

		$result = $this->get_oci()->oci_api_call('emailDomains/' . rawurlencode($domain_id), 'DELETE');

		if (is_wp_error($result)) {
			wu_log_add('integration-oracle-oci', sprintf('Failed to delete OCI email domain for "%s". Reason: %s', $domain, $result->get_error_message()), LogLevel::ERROR);

			return;
		}

		wu_log_add('integration-oracle-oci', sprintf('Deleted OCI email domain for "%s".', $domain));
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $domain The domain name.
	 */
	public function verify_domain(string $domain): array {

		$email_domain = $this->get_or_create_email_domain($domain);

		if (is_wp_error($email_domain)) {
			return [
				'success' => false,
				'message' => $email_domain->get_error_message(),
			];
		}

		$dkim = $this->get_or_create_dkim($email_domain, $domain);

		if (is_wp_error($dkim)) {
			return [
				'success' => false,
				'message' => $dkim->get_error_message(),
			];
		}

		$approved_sender = $this->get_or_create_approved_sender($domain);

		if (is_wp_error($approved_sender)) {
			return [
				'success' => false,
				'message' => $approved_sender->get_error_message(),
			];
		}

		return [
			'success'         => true,
			'approved_sender' => $approved_sender['emailAddress'] ?? $approved_sender['email_address'] ?? $this->get_default_approved_sender_address(
				$domain
			),
			'dns_records'     => $this->build_dns_records($domain, $email_domain, $dkim),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $domain The domain name.
	 */
	public function get_domain_verification_status(string $domain): array {

		$result = $this->get_email_domain($domain);

		if (is_wp_error($result)) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'message' => $result->get_error_message(),
			];
		}

		$status = $result['lifecycleState'] ?? $result['lifecycle_state'] ?? $result['status'] ?? 'unknown';

		return [
			'success' => true,
			'status'  => strtolower((string) $status),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $domain The domain name.
	 */
	public function get_domain_dns_records(string $domain): array {

		$email_domain = $this->get_email_domain($domain);

		if (is_wp_error($email_domain)) {
			return [
				'success' => false,
				'message' => $email_domain->get_error_message(),
			];
		}

		$dkim = $this->get_or_create_dkim($email_domain, $domain);

		if (is_wp_error($dkim)) {
			return [
				'success' => false,
				'message' => $dkim->get_error_message(),
			];
		}

		return [
			'success'     => true,
			'dns_records' => $this->build_dns_records($domain, $email_domain, $dkim),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $from    The sender email address.
	 * @param string $to      The recipient email address.
	 * @param string $subject The email subject.
	 * @param string $body    The email body.
	 * @param array  $headers Optional headers.
	 */
	public function send_email(string $from, string $to, string $subject, string $body, array $headers = []): array {

		return [
			'success' => false,
			'message' => __('OCI Email Delivery sending is handled by the configured SMTP transport. This integration manages OCI domain, SPF, DKIM, and DMARC setup.', 'ultimate-multisite'),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $domain The domain name.
	 * @param string $period The metrics period.
	 */
	public function get_sending_statistics(string $domain, string $period = '24h'): array {

		return [
			'success'    => true,
			'sent'       => 0,
			'delivered'  => 0,
			'bounced'    => 0,
			'complaints' => 0,
			'message'    => __('OCI Email Delivery delivery metrics are available in OCI Monitoring, not through this transactional email capability.', 'ultimate-multisite'),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $domain      The domain name.
	 * @param int    $max_per_day Maximum emails allowed per day.
	 */
	public function set_sending_quota(string $domain, int $max_per_day): array {

		return [
			'success' => true,
			'message' => __('Sending quota management is handled at the OCI tenancy/account level via Oracle Cloud Console.', 'ultimate-multisite'),
		];
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection() {

		return $this->get_oci()->test_connection();
	}

	/**
	 * Create or return an existing OCI email domain.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @return array|\WP_Error
	 */
	private function get_or_create_email_domain(string $domain) {

		$existing = $this->get_email_domain($domain);

		if ( ! is_wp_error($existing) && ! empty($existing)) {
			return $existing;
		}

		$body = [
			'compartmentId' => $this->get_oci()->get_compartment_ocid(),
			'name'          => $domain,
		];

		$body = apply_filters('wu_oci_create_email_domain_body', $body, $domain);

		$result = $this->get_oci()->oci_api_call('emailDomains', 'POST', $body);

		if (is_wp_error($result) && $this->is_conflict($result)) {
			// Another run created it first: reuse.
			$existing = $this->get_email_domain($domain);

			return is_wp_error($existing) ? $result : $existing;
		}

		if ( ! is_wp_error($result)) {
			wu_log_add('integration-oracle-oci', sprintf('Created OCI Email Delivery domain for "%s".', $domain));
		}

		return $result;
	}

	/**
	 * Locate an OCI email domain by name.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @return array|\WP_Error
	 */
	private function get_email_domain(string $domain) {

		$result = $this->get_oci()->oci_api_call(
			'emailDomains?compartmentId=' . rawurlencode($this->get_oci()->get_compartment_ocid()) . '&name=' . rawurlencode($domain)
		);

		if (is_wp_error($result)) {
			return $result;
		}

		$items = $result['items'] ?? $result;

		if (isset($items['name'])) {
			return $items;
		}

		if (is_array($items)) {
			foreach ($items as $item) {
				if (isset($item['name']) && strtolower($domain) === strtolower($item['name'])) {
					return $item;
				}
			}
		}

		return new \WP_Error(
			'oracle-oci-domain-not-found',
			sprintf(
				/* translators: %s is a domain name. */
				__('OCI email domain "%s" was not found.', 'ultimate-multisite'),
				$domain
			)
		);
	}

	/**
	 * Create or return an existing DKIM record for an OCI email domain.
	 *
	 * @since 2.5.0
	 *
	 * @param array  $email_domain OCI email domain object.
	 * @param string $domain       Domain name.
	 * @return array|\WP_Error
	 */
	private function get_or_create_dkim(array $email_domain, string $domain) {

		$domain_id = $email_domain['id'] ?? '';

		if ( ! $domain_id) {
			return new \WP_Error(
				'oracle-oci-domain-id-missing',
				__('OCI email domain response did not include an ID.', 'ultimate-multisite')
			);
		}

		$existing = $this->get_oci()->oci_api_call('dkims?emailDomainId=' . rawurlencode($domain_id));

		if ( ! is_wp_error($existing)) {
			$items = $existing['items'] ?? $existing;

			if (isset($items['id'])) {
				return $this->get_dkim_details($domain_id, $items);
			}

			if (is_array($items) && ! empty($items)) {
				return $this->get_dkim_details($domain_id, reset($items));
			}
		}

		$selector = sanitize_key(
			apply_filters('wu_oci_dkim_selector', 'ultimate-multisite', $domain, $email_domain)
		);
		$body     = apply_filters(
			'wu_oci_create_dkim_body',
			[
				'name'          => $selector,
				'emailDomainId' => $domain_id,
			],
			$domain,
			$email_domain
		);

		$created = $this->get_oci()->oci_api_call('dkims', 'POST', $body);

		if (is_wp_error($created)) {
			return $created;
		}

		wu_log_add('integration-oracle-oci', sprintf('Created OCI DKIM selector "%s" for "%s".', $selector, $domain));

		return $this->wait_for_dkim_dns_fields($domain_id, $created);
	}

	/**
	 * Fetch a DKIM resource detail response when a list item omits DNS values.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain_id OCI email domain OCID.
	 * @param array  $dkim      OCI DKIM summary or detail response.
	 * @return array|\WP_Error
	 */
	private function get_dkim_details(string $domain_id, array $dkim) {

		if ($this->dkim_has_dns_fields($dkim)) {
			return $dkim;
		}

		$dkim_id = $dkim['id'] ?? '';

		if ( ! $dkim_id) {
			return $dkim;
		}

		$result = $this->get_oci()->oci_api_call(
			'dkims/' . rawurlencode($dkim_id)
		);

		if (is_wp_error($result)) {
			return $result;
		}

		return array_merge($dkim, $result);
	}

	/**
	 * Wait briefly for newly-created DKIM DNS fields to become available.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain_id OCI email domain OCID.
	 * @param array  $dkim      Newly-created OCI DKIM response.
	 * @return array|\WP_Error
	 */
	private function wait_for_dkim_dns_fields(string $domain_id, array $dkim) {

		$attempts = (int) apply_filters('wu_oci_dkim_dns_field_poll_attempts', 3, $dkim, $domain_id);
		$attempts = max(1, min(5, $attempts));

		for ($attempt = 1; $attempt <= $attempts; $attempt++) {
			$details = $this->get_dkim_details($domain_id, $dkim);

			if (is_wp_error($details)) {
				return $details;
			}

			if ($this->dkim_has_dns_fields($details)) {
				return $details;
			}

			if ($attempt < $attempts) {
				sleep(1);
			}
		}

		return $dkim;
	}

	/**
	 * Check whether a DKIM response includes enough DNS data to publish.
	 *
	 * @since 2.5.0
	 *
	 * @param array $dkim OCI DKIM response.
	 * @return bool
	 */
	private function dkim_has_dns_fields(array $dkim): bool {

		return ! empty($this->get_dkim_value($dkim));
	}

	/**
	 * Create or return an existing OCI approved sender for a domain.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @return array|\WP_Error
	 */
	private function get_or_create_approved_sender(string $domain) {

		return $this->get_or_create_approved_sender_address($this->get_default_approved_sender_address($domain), $domain);
	}

	/**
	 * Create or return an existing OCI approved sender for a specific address.
	 *
	 * An HTTP 409 Conflict from OCI means the sender already exists and is
	 * treated as a reuse.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $email_address Sender email address.
	 * @param string $domain        Domain name.
	 * @return array|\WP_Error
	 */
	private function get_or_create_approved_sender_address(string $email_address, string $domain) {

		$existing = $this->get_approved_sender($email_address);

		if ( ! is_wp_error($existing) && ! empty($existing)) {
			return $existing;
		}

		$body = apply_filters(
			'wu_oci_create_approved_sender_body',
			[
				'compartmentId' => $this->get_oci()->get_compartment_ocid(),
				'emailAddress'  => $email_address,
			],
			$domain
		);

		$result = $this->get_oci()->oci_api_call('senders', 'POST', $body);

		if (is_wp_error($result) && $this->is_conflict($result)) {
			// The sender already exists in OCI (observed as HTTP 409): reuse it.
			$conflicted = $this->get_approved_sender($email_address);

			if ( ! is_wp_error($conflicted)) {
				return $conflicted;
			}
		}

		if (is_wp_error($result)) {
			return new \WP_Error(
				'oracle-oci-approved-sender-create-failed',
				sprintf(
					/* translators: 1: email address, 2: OCI API error message. */
					__('Failed to create OCI approved sender "%1$s": %2$s', 'ultimate-multisite'),
					$email_address,
					$result->get_error_message()
				)
			);
		}

		wu_log_add('integration-oracle-oci', sprintf('Created OCI approved sender "%s".', $email_address));

		return $result;
	}

	/**
	 * Locate an OCI approved sender by email address.
	 *
	 * @since 2.5.0
	 *
	 * @param string $email_address Sender email address.
	 * @return array|\WP_Error
	 */
	private function get_approved_sender(string $email_address) {

		$query  = 'senders?compartmentId=' . rawurlencode($this->get_oci()->get_compartment_ocid());
		$query .= '&emailAddress=' . rawurlencode($email_address);
		$result = $this->get_oci()->oci_api_call($query);

		if (is_wp_error($result)) {
			return $result;
		}

		$items = $result['items'] ?? $result;

		if (isset($items['emailAddress']) || isset($items['email_address'])) {
			return $items;
		}

		if (is_array($items)) {
			foreach ($items as $item) {
				$item_address = $item['emailAddress'] ?? $item['email_address'] ?? '';

				if (strtolower($email_address) === strtolower($item_address)) {
					return $item;
				}
			}
		}

		return new \WP_Error(
			'oracle-oci-approved-sender-not-found',
			__('OCI approved sender was not found.', 'ultimate-multisite')
		);
	}

	/**
	 * Build the default approved sender address for a domain.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @return string
	 */
	private function get_default_approved_sender_address(string $domain): string {

		$local_part = apply_filters(
			'wu_oci_approved_sender_local_part',
			$this->get_oci()->get_approved_sender_local_part(),
			$domain
		);
		$local_part = sanitize_key($local_part) ?: 'support';

		return $local_part . '@' . $domain;
	}

	/**
	 * Build DNS records from OCI Email Delivery responses.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain       Domain name.
	 * @param array  $email_domain OCI email domain response.
	 * @param array  $dkim         OCI DKIM response.
	 * @return array<array{type: string, name: string, value: string}>
	 */
	private function build_dns_records(string $domain, array $email_domain, array $dkim): array {

		$records = [
			[
				'type'  => 'TXT',
				'name'  => $domain,
				'value' => 'v=spf1 include:' . $this->get_oci()->get_spf_include() . ' ~all',
			],
			[
				'type'  => 'TXT',
				'name'  => '_dmarc.' . $domain,
				'value' => 'v=DMARC1; p=none',
			],
		];

		$dkim_record = $this->extract_dkim_record($domain, $dkim);

		if ($dkim_record) {
			$records[] = $dkim_record;
		}

		return apply_filters('wu_oci_email_dns_records', $records, $domain, $email_domain, $dkim);
	}

	/**
	 * Extract a DKIM DNS record from flexible OCI response shapes.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @param array  $dkim   OCI DKIM response.
	 * @return array{type: string, name: string, value: string}|null
	 */
	private function extract_dkim_record(string $domain, array $dkim): ?array {

		$name  = $this->get_dkim_name($domain, $dkim);
		$value = $this->get_dkim_value($dkim);
		$type  = $this->is_cname_dkim($dkim) ? 'CNAME' : 'TXT';

		if ( ! $name) {
			$selector = $dkim['name'] ?? $dkim['selector'] ?? 'ultimate-multisite';
			$name     = $selector . '._domainkey.' . $domain;
		}

		if ( ! $value) {
			return null;
		}

		return [
			'type'  => $type,
			'name'  => $name,
			'value' => $value,
		];
	}

	/**
	 * Extract the DKIM DNS record name from flexible OCI response shapes.
	 *
	 * @since 2.5.0
	 *
	 * @param string $domain Domain name.
	 * @param array  $dkim   OCI DKIM response.
	 * @return string
	 */
	private function get_dkim_name(string $domain, array $dkim): string {

		$name = $dkim['dnsSubdomainName'] ?? $dkim['dns_subdomain_name'] ?? $dkim['dnsName'] ?? '';
		$name = $name ?: ($dkim['dnsCnameRecordName'] ?? $dkim['cnameRecordName'] ?? '');

		if ($name) {
			return $name;
		}

		$selector = $dkim['name'] ?? $dkim['selector'] ?? 'ultimate-multisite';

		return $selector . '._domainkey.' . $domain;
	}

	/**
	 * Extract the DKIM DNS record value from flexible OCI response shapes.
	 *
	 * @since 2.5.0
	 *
	 * @param array $dkim OCI DKIM response.
	 * @return string
	 */
	private function get_dkim_value(array $dkim): string {

		$value = $dkim['dnsTxtRecordValue'] ?? $dkim['dns_txt_record_value'] ?? $dkim['txtRecordValue'] ?? '';

		return (string) ($value ?: ($dkim['dnsCnameRecordValue'] ?? $dkim['cnameRecordValue'] ?? ''));
	}

	/**
	 * Determine whether the DKIM response represents a CNAME record.
	 *
	 * @since 2.5.0
	 *
	 * @param array $dkim OCI DKIM response.
	 * @return bool
	 */
	private function is_cname_dkim(array $dkim): bool {

		return ! empty($dkim['dnsCnameRecordValue'])
			|| ! empty($dkim['cnameRecordValue'])
			|| ! empty($dkim['dnsCnameRecordName'])
			|| ! empty($dkim['cnameRecordName']);
	}

	/**
	 * Determine whether an OCI error is an HTTP 409 Conflict (resource already exists).
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $error The error returned by oci_api_call().
	 * @return bool
	 */
	private function is_conflict(\WP_Error $error): bool {

		$data = $error->get_error_data();

		return is_array($data) && 409 === (int) ($data['status'] ?? 0);
	}

	/**
	 * Provisions a requested sender right after the customer asked for it.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address The sender address.
	 * @param int    $site_id The site ID.
	 * @param Domain $domain  The domain the sender belongs to.
	 * @return void
	 */
	public function on_sender_requested($address, $site_id, $domain): void {

		if ( ! $domain instanceof Domain) {
			return;
		}

		$records = wu_get_domain_transactional_senders($domain);
		$record  = $records[ strtolower((string) $address) ] ?? null;

		if ( ! is_array($record)) {
			return;
		}

		$this->domain_state_cache = [];

		$this->process_sender($domain, $record);
	}

	/**
	 * Reacts to sender status changes: schedules polling and cleans up OCI.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address    The sender address.
	 * @param int    $site_id    The site ID.
	 * @param string $old_status The previous status.
	 * @param string $new_status The new status.
	 * @return void
	 */
	public function on_sender_status_changed($address, $site_id, $old_status, $new_status): void {

		if ('removed' === $new_status) {
			$this->delete_unreferenced_approved_sender((string) $address);

			return;
		}

		if (in_array($new_status, wu_get_transactional_sender_pending_statuses(), true)) {
			$this->schedule_poll();
		}
	}

	/**
	 * Revokes senders that belong to a previous owner when a domain is saved.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $data   The saved data.
	 * @param mixed $domain The saved domain.
	 * @param bool  $is_new Whether the domain was just created.
	 * @return void
	 */
	public function on_domain_saved($data, $domain, $is_new = false): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter

		if ($domain instanceof Domain && $domain->get_id()) {
			wu_revoke_stale_transactional_senders($domain);
		}
	}

	/**
	 * Marks every sender of a domain as removed before the domain is deleted.
	 *
	 * @since n.e.x.t
	 *
	 * @param mixed $domain The domain about to be deleted.
	 * @return void
	 */
	public function on_domain_pre_delete($domain): void {

		if ($domain instanceof Domain && $domain->get_id()) {
			wu_revoke_domain_transactional_senders($domain);
		}
	}

	/**
	 * Deletes an OCI approved sender unless another record still references it.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address The sender address.
	 * @return void
	 */
	private function delete_unreferenced_approved_sender(string $address): void {

		$address = strtolower($address);
		$parts   = explode('@', $address);

		/**
		 * Filters whether the OCI approved sender is deleted when its last reference is removed.
		 *
		 * @since n.e.x.t
		 *
		 * @param bool   $delete  Whether to delete. Default true.
		 * @param string $address The sender address.
		 */
		if (2 !== count($parts) || ! apply_filters('wu_oci_delete_approved_sender_on_removal', true, $address)) {
			return;
		}

		$domain = wu_get_domain_by_domain($parts[1]);

		if ($domain) {
			$records = wu_get_domain_transactional_senders($domain);

			if (isset($records[ $address ]) && 'removed' !== ($records[ $address ]['status'] ?? '')) {
				// Another site claimed the same address after a transfer: keep it.
				return;
			}
		}

		$sender = $this->get_approved_sender($address);

		if (is_wp_error($sender) || empty($sender['id'])) {
			return;
		}

		$result = $this->get_oci()->oci_api_call('senders/' . rawurlencode($sender['id']), 'DELETE');

		if (is_wp_error($result)) {
			wu_log_add('integration-oracle-oci', sprintf('Failed to delete OCI approved sender "%s". Reason: %s', $address, $result->get_error_message()), LogLevel::ERROR);

			return;
		}

		wu_log_add('integration-oracle-oci', sprintf('Deleted OCI approved sender "%s".', $address));
	}

	/**
	 * Provisions (idempotently) and re-evaluates a single sender record.
	 *
	 * OCI errors leave the sender in `provisioning` with the error recorded so
	 * the next poll retries it.
	 *
	 * @since n.e.x.t
	 *
	 * @param Domain $domain The domain holding the record.
	 * @param array  $record The sender record.
	 * @return void
	 */
	public function process_sender(Domain $domain, array $record): void {

		$address = (string) ($record['address'] ?? '');

		if ('' === $address) {
			return;
		}

		if ((int) ($record['site_id'] ?? 0) !== (int) $domain->get_blog_id()) {
			// The domain moved to another site: revoke for the old owner.
			wu_update_transactional_sender($domain, $address, ['status' => 'removed']);

			return;
		}

		$domain_name = strtolower((string) $domain->get_domain());
		$state       = $this->get_domain_state($domain_name);

		if (is_wp_error($state)) {
			$this->apply_sender_status($domain, $record, 'provisioning', $state->get_error_message());

			return;
		}

		$sender = $this->get_or_create_approved_sender_address($address, $domain_name);

		if (is_wp_error($sender)) {
			$this->apply_sender_status($domain, $record, 'provisioning', $sender->get_error_message());

			return;
		}

		[$status, $message] = $this->resolve_sender_status($sender, $state['dkim']);

		$this->apply_sender_status($domain, $record, $status, $message);
	}

	/**
	 * Returns the OCI email domain and DKIM for a domain, creating them when missing.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain_name The domain name.
	 * @return array{email_domain: array, dkim: array}|\WP_Error
	 */
	private function get_domain_state(string $domain_name) {

		if (isset($this->domain_state_cache[ $domain_name ])) {
			return $this->domain_state_cache[ $domain_name ];
		}

		$email_domain = $this->get_or_create_email_domain($domain_name);

		$dkim = is_wp_error($email_domain) ? $email_domain : $this->get_or_create_dkim($email_domain, $domain_name);

		if (is_wp_error($dkim)) {
			$this->domain_state_cache[ $domain_name ] = $dkim;
		} else {
			$this->domain_state_cache[ $domain_name ] = [
				'email_domain' => $email_domain,
				'dkim'         => $dkim,
			];
		}

		return $this->domain_state_cache[ $domain_name ];
	}

	/**
	 * Maps OCI lifecycle states to a sender status.
	 *
	 * A sender is verified only when both the approved sender and the domain's DKIM are ACTIVE.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $sender OCI approved sender.
	 * @param array $dkim   OCI DKIM (or an array carrying its lifecycleState).
	 * @return array{0: string, 1: string} Status and an optional message.
	 */
	private function resolve_sender_status(array $sender, array $dkim): array {

		$sender_state = strtoupper((string) ($sender['lifecycleState'] ?? $sender['lifecycle_state'] ?? ''));
		$dkim_state   = strtoupper((string) ($dkim['lifecycleState'] ?? $dkim['lifecycle_state'] ?? ''));

		if (in_array($sender_state, ['FAILED', 'DELETING', 'DELETED'], true)) {
			return [
				'refused',
				sprintf(
					/* translators: %s is an OCI lifecycle state, e.g. FAILED. */
					__('OCI reports the approved sender as %s.', 'ultimate-multisite'),
					$sender_state
				),
			];
		}

		if ('ACTIVE' === $sender_state && 'ACTIVE' === $dkim_state) {
			return ['verified', ''];
		}

		return ['pending_dns', (string) ($dkim['lifecycleDetails'] ?? '')];
	}

	/**
	 * Applies a status to a sender record, skipping writes when nothing changed.
	 *
	 * @since n.e.x.t
	 *
	 * @param Domain $domain  The domain holding the record.
	 * @param array  $record  The current record.
	 * @param string $status  The new status.
	 * @param string $message The message to keep as last_error.
	 * @return void
	 */
	private function apply_sender_status(Domain $domain, array $record, string $status, string $message = ''): void {

		if (($record['status'] ?? '') === $status && (string) ($record['last_error'] ?? '') === $message) {
			return;
		}

		if ('' !== $message) {
			wu_log_add('integration-oracle-oci', sprintf('Sender "%s" is %s: %s', $record['address'], $status, $message), 'provisioning' === $status ? LogLevel::ERROR : LogLevel::INFO);
		}

		wu_update_transactional_sender(
			$domain,
			$record['address'],
			[
				'status'     => $status,
				'last_error' => $message,
			]
			);
	}

	/**
	 * Schedules a WP-Cron poll of non-terminal senders on the main site.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule_poll(int $delay = self::POLL_INTERVAL): void {

		wu_switch_blog_and_run(
			function () use ($delay) {

				if ( ! wp_next_scheduled(self::POLL_HOOK)) {
					wp_schedule_single_event(time() + $delay, self::POLL_HOOK);
				}

				return true;
			}
		);
	}

	/**
	 * Makes sure a poll is scheduled while there is work left to do.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function maybe_schedule_poll(): void {

		if (get_site_option(self::BACKFILL_DONE_OPTION) && empty(wu_get_pending_transactional_sender_domain_ids())) {
			return;
		}

		$this->schedule_poll();
	}

	/**
	 * Acquires the poll lock so overlapping cron runs do nothing.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	private function acquire_poll_lock(): bool {

		$now = time();

		if (add_site_option(self::LOCK_OPTION, $now)) {
			return true;
		}

		if ($now - (int) get_site_option(self::LOCK_OPTION, 0) > self::LOCK_TTL) {
			delete_site_option(self::LOCK_OPTION);

			return (bool) add_site_option(self::LOCK_OPTION, $now);
		}

		return false;
	}

	/**
	 * Cron callback: backfills existing domains and polls non-terminal senders.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function poll_senders(): void {

		if ( ! $this->acquire_poll_lock()) {
			return;
		}

		try {
			$this->domain_state_cache = [];

			$this->backfill_existing_senders();
			$this->poll_pending_senders();
		} finally {
			delete_site_option(self::LOCK_OPTION);
		}

		if ( ! get_site_option(self::BACKFILL_DONE_OPTION) || ! empty(wu_get_pending_transactional_sender_domain_ids())) {
			$this->schedule_poll();
		}
	}

	/**
	 * Re-evaluates every non-terminal sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	private function poll_pending_senders(): void {

		$budget  = self::POLL_BATCH;
		$pending = wu_get_pending_transactional_sender_domain_ids();

		foreach ($pending as $domain_id) {
			$domain = wu_get_domain($domain_id);

			if ( ! $domain) {
				update_site_option('wu_transactional_senders_pending', array_values(array_diff($pending, [$domain_id])));

				continue;
			}

			$records     = wu_get_domain_transactional_senders($domain);
			$has_pending = false;

			foreach ($records as $record) {
				if ( ! is_array($record) || ! in_array($record['status'] ?? '', wu_get_transactional_sender_pending_statuses(), true)) {
					continue;
				}

				$has_pending = true;

				if ($budget <= 0) {
					continue;
				}

				--$budget;

				$this->process_sender($domain, $record);
			}

			if ( ! $has_pending) {
				// Resynchronize a stale pending index entry.
				wu_save_domain_transactional_senders($domain, $records);
			}
		}
	}

	/**
	 * Imports the default approved sender of domains provisioned before sender management existed.
	 *
	 * OCI state is only read, never created: a domain appears as verified (or
	 * pending DNS) only when its approved sender already exists in OCI.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	private function backfill_existing_senders(): void {

		if (get_site_option(self::BACKFILL_DONE_OPTION)) {
			return;
		}

		$offset  = (int) get_site_option(self::BACKFILL_OFFSET_OPTION, 0);
		$domains = wu_get_domains(
			[
				'number'  => self::BACKFILL_BATCH,
				'offset'  => $offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			]
		);

		if (empty($domains)) {
			update_site_option(self::BACKFILL_DONE_OPTION, 1);

			return;
		}

		$processed = 0;

		foreach ($domains as $domain) {
			if ( ! $this->backfill_domain($domain)) {
				// Transient OCI failure: retry from this domain on the next run.
				break;
			}

			++$processed;
		}

		update_site_option(self::BACKFILL_OFFSET_OPTION, $offset + $processed);
	}

	/**
	 * Imports one domain's default approved sender, if OCI already has it.
	 *
	 * @since n.e.x.t
	 *
	 * @param Domain $domain The domain.
	 * @return bool False when OCI could not be read and the domain must be retried.
	 */
	private function backfill_domain(Domain $domain): bool {

		$site_id     = (int) $domain->get_blog_id();
		$domain_name = strtolower((string) $domain->get_domain());

		if ($site_id <= 0 || ! $domain->is_active() || ! empty(wu_get_domain_transactional_senders($domain))) {
			return true;
		}

		$address = $this->get_default_approved_sender_address($domain_name);
		$sender  = $this->get_approved_sender($address);

		if (is_wp_error($sender)) {
			return 'oracle-oci-approved-sender-not-found' === $sender->get_error_code();
		}

		$email_domain = $this->get_email_domain($domain_name);

		if (is_wp_error($email_domain)) {
			return 'oracle-oci-domain-not-found' === $email_domain->get_error_code();
		}

		$dkim_state = $this->get_dkim_lifecycle_state($email_domain);

		if (is_wp_error($dkim_state)) {
			return false;
		}

		[$status] = $this->resolve_sender_status($sender, ['lifecycleState' => $dkim_state]);

		wu_register_transactional_sender_record($domain, $address, $status, ! $this->site_has_default_sender($site_id));

		return true;
	}

	/**
	 * Reads (without creating) the lifecycle state of an OCI email domain's DKIM.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $email_domain OCI email domain object.
	 * @return string|\WP_Error Upper-case state, or empty string when no DKIM exists.
	 */
	private function get_dkim_lifecycle_state(array $email_domain) {

		$result = $this->get_oci()->oci_api_call('dkims?emailDomainId=' . rawurlencode((string) ($email_domain['id'] ?? '')));

		if (is_wp_error($result)) {
			return $result;
		}

		$items = $result['items'] ?? $result;

		if (isset($items['id'])) {
			$items = [$items];
		}

		$first = is_array($items) ? reset($items) : false;

		if ( ! is_array($first)) {
			return '';
		}

		return strtoupper((string) ($first['lifecycleState'] ?? $first['lifecycle_state'] ?? ''));
	}
}
