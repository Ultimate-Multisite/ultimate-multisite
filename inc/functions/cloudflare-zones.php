<?php
/**
 * Cloudflare Zone Functions
 *
 * @package WP_Ultimo
 * @subpackage Functions
 * @since n.e.x.t
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Ensures a Cloudflare zone exists for a domain in the network's Cloudflare account.
 *
 * Reuses a zone the account already has for the domain's registrable domain
 * (apex), otherwise creates one. Safe to call repeatedly: it never creates a
 * second zone. When the zone is still waiting for the customer to change
 * nameservers, the `wu_cloudflare_zone_pending` action fires; once Cloudflare
 * reports it active, `wu_cloudflare_zone_activated` fires and the web records
 * are published.
 *
 * Requires the Cloudflare integration to be enabled and configured with the
 * optional `WU_CLOUDFLARE_ACCOUNT_ID`.
 *
 * @since n.e.x.t
 *
 * @param string $domain  The domain name. A subdomain resolves to its apex.
 * @param int    $site_id Optional. The ID of the site the domain belongs to. Defaults to the site it is mapped to.
 * @return array|\WP_Error {
 *     The zone details, or an error.
 *
 *     @type string   $zone_id      The Cloudflare zone ID.
 *     @type string   $status       The zone status, e.g. pending or active.
 *     @type string[] $name_servers Nameservers the customer must switch to.
 * }
 */
function wu_cloudflare_ensure_zone($domain, $site_id = 0) {

	$registry    = \WP_Ultimo\Integrations\Integration_Registry::get_instance();
	$integration = $registry->get('cloudflare');
	$module      = $registry->get_capability('cloudflare', 'domain-mapping');

	if ( ! $integration || ! $module instanceof \WP_Ultimo\Integrations\Providers\Cloudflare\Cloudflare_Domain_Mapping) {
		return new \WP_Error('cloudflare-unavailable', __('The Cloudflare integration is not available.', 'ultimate-multisite'));
	}

	if ( ! $integration->is_enabled() || ! $integration->is_setup()) {
		return new \WP_Error('cloudflare-not-configured', __('The Cloudflare integration is not enabled and configured.', 'ultimate-multisite'));
	}

	if ( ! $module->get_integration()) {
		$module->set_integration($integration);
	}

	return $module->ensure_zone((string) $domain, (int) $site_id);
}
