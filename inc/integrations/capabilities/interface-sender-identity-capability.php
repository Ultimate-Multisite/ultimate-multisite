<?php
/**
 * Sender Identity Capability Interface.
 *
 * Optional companion to Transactional_Email_Capability for providers that
 * require each From address (sender identity) to be registered and verified
 * before it can be used, such as OCI Email Delivery approved senders.
 *
 * Core only exposes the provider primitives. Keeping a list of senders per
 * site, polling their status and the customer UI are left to addons.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Capabilities
 * @since n.e.x.t
 */

namespace WP_Ultimo\Integrations\Capabilities;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Interface for capability modules that manage provider-side sender identities.
 *
 * Status values returned by implementations:
 *
 * - `verified`    The provider accepts mail from the address.
 * - `pending_dns` The identity exists but its domain authentication (e.g. DKIM) is not active yet.
 * - `refused`     The provider rejected or is deleting the identity.
 * - `not_found`   The identity does not exist at the provider.
 *
 * A transient provider failure is reported with `success => false` and a
 * message; callers should retry later.
 *
 * Implementations do not check who owns an address. Callers must make sure
 * the address domain belongs to the site or customer acting on it before
 * calling these methods. `message` values are plain text and must be escaped
 * on output.
 *
 * @since n.e.x.t
 */
interface Sender_Identity_Capability {

	/**
	 * Sender identity is usable.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const STATUS_VERIFIED = 'verified';

	/**
	 * Sender identity exists but its domain authentication is not active yet.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const STATUS_PENDING_DNS = 'pending_dns';

	/**
	 * Sender identity was refused by the provider.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const STATUS_REFUSED = 'refused';

	/**
	 * Sender identity does not exist at the provider.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const STATUS_NOT_FOUND = 'not_found';

	/**
	 * Create the sender identity, or reuse it when it already exists.
	 *
	 * Must be idempotent. Implementations also make sure the address domain is
	 * set up for authentication at the provider.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address The full sender email address.
	 * @return array{
	 *   success: bool,
	 *   status?: string,
	 *   message?: string
	 * }
	 */
	public function create_sender_identity(string $address);

	/**
	 * Read the current status of a sender identity without creating anything.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address The full sender email address.
	 * @return array{
	 *   success: bool,
	 *   status?: string,
	 *   message?: string
	 * }
	 */
	public function get_sender_identity_status(string $address);

	/**
	 * Delete a sender identity. Deleting a missing identity succeeds.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $address The full sender email address.
	 * @return array{
	 *   success: bool,
	 *   message?: string
	 * }
	 */
	public function delete_sender_identity(string $address);

	/**
	 * The local part (before the @) the provider uses for a domain's first sender.
	 *
	 * Used as the suggestion when customers add senders, and to find senders
	 * the provider created automatically when a domain was added.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_suggested_sender_local_part();
}
