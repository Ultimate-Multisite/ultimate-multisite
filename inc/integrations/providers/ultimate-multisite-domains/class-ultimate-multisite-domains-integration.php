<?php
/**
 * Ultimate Multisite Domains Integration.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Providers/Ultimate_Multisite_Domains
 * @since n.e.x.t
 */

namespace WP_Ultimo\Integrations\Providers\Ultimate_Multisite_Domains;

use WP_Ultimo\Domain_Registration\Domain_Registration_Client;
use WP_Ultimo\Integrations\Integration;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Domain registration through the network's UltimateMultisite.com account.
 *
 * Unlike the other registrars there are no API credentials to enter: the
 * integration is ready as soon as the network is connected to an
 * UltimateMultisite.com account.
 *
 * @since n.e.x.t
 */
class Ultimate_Multisite_Domains_Integration extends Integration {

	/**
	 * Integration ID.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const ID = 'ultimate-multisite-domains';

	/**
	 * Service client.
	 *
	 * @since n.e.x.t
	 * @var Domain_Registration_Client|null
	 */
	protected $client;

	/**
	 * Constructor.
	 *
	 * @since n.e.x.t
	 */
	public function __construct() {

		parent::__construct(self::ID, __('Ultimate Multisite Domains', 'ultimate-multisite'));

		$this->enabled_option_key = 'wu_integrations_enabled';

		$this->set_description(__('Register domains for your customers through your UltimateMultisite.com account. No reseller account or API keys needed.', 'ultimate-multisite'));
		$this->set_supports(['no-instructions', 'no-config']);
	}

	/**
	 * Whether the service is offered on this network.
	 *
	 * Off until the service is launched. Enable early with the
	 * WU_DOMAIN_REGISTRATION_SERVICE constant or the filter.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public static function is_available() {

		$enabled = defined('WU_DOMAIN_REGISTRATION_SERVICE') && WU_DOMAIN_REGISTRATION_SERVICE;

		/**
		 * Filters whether the domain registration service is offered.
		 *
		 * @since n.e.x.t
		 *
		 * @param bool $enabled Whether the service is offered.
		 */
		return (bool) apply_filters('wu_domain_registration_service_enabled', $enabled);
	}

	/**
	 * Returns the service client.
	 *
	 * @since n.e.x.t
	 * @return Domain_Registration_Client
	 */
	public function get_client() {

		if (null === $this->client) {
			$this->client = new Domain_Registration_Client();
		}

		return $this->client;
	}

	/**
	 * Replaces the service client.
	 *
	 * @since n.e.x.t
	 *
	 * @param Domain_Registration_Client $client The client to use.
	 * @return void
	 */
	public function set_client(Domain_Registration_Client $client) {

		$this->client = $client;
	}

	/**
	 * The integration is set up when the network is connected to an account.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function is_setup(): bool {

		return $this->get_client()->is_connected();
	}

	/**
	 * Tests the connection by reading the account state.
	 *
	 * @since n.e.x.t
	 * @return true|\WP_Error
	 */
	public function test_connection() {

		$account = $this->get_client()->get_account();

		if (is_wp_error($account)) {
			return $account;
		}

		return true;
	}
}
