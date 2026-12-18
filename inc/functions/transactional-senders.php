<?php
/**
 * Transactional Sender Functions
 *
 * Provider-neutral storage and API for the per-domain list of transactional
 * email senders a site owner may send from. Providers (for example the Oracle
 * OCI Email Delivery integration) provision and verify the senders; this file
 * owns the persisted list, the authorization rules and the public read API.
 *
 * Senders are stored as `wu_domain` meta, keyed by address, so they follow the
 * lifecycle of the mapped domain they belong to.
 *
 * @package WP_Ultimo\Functions
 * @since   n.e.x.t
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

use WP_Ultimo\Models\Domain;

/*
 * Writers (cron on the main site, ajax on a customer site) and readers run in
 * different blog contexts, so the cache group must not be blog-scoped.
 */
if (function_exists('wp_cache_add_global_groups')) {
	wp_cache_add_global_groups(['wu_transactional_senders']);
}

/**
 * Returns the meta key used to persist senders on a domain.
 *
 * @since n.e.x.t
 * @return string
 */
function wu_get_transactional_senders_meta_key() {

	return 'wu_transactional_senders';
}

/**
 * Returns every valid sender status.
 *
 * @since n.e.x.t
 * @return string[]
 */
function wu_get_transactional_sender_statuses() {

	return ['requested', 'provisioning', 'pending_dns', 'verified', 'refused', 'removed'];
}

/**
 * Returns the statuses that still need to be polled (non-terminal statuses).
 *
 * @since n.e.x.t
 * @return string[]
 */
function wu_get_transactional_sender_pending_statuses() {

	return ['requested', 'provisioning', 'pending_dns'];
}

/**
 * Checks whether a provider is currently managing transactional senders.
 *
 * Providers opt in by returning true from the `wu_transactional_senders_enabled` filter.
 *
 * @since n.e.x.t
 * @return bool
 */
function wu_transactional_senders_enabled() {

	/**
	 * Filters whether a provider manages per-domain transactional senders.
	 *
	 * @since n.e.x.t
	 *
	 * @param bool $enabled Whether sender management is available.
	 */
	return (bool) apply_filters('wu_transactional_senders_enabled', false);
}

/**
 * Returns the maximum number of senders a site may have.
 *
 * @since n.e.x.t
 *
 * @param int $site_id The site ID.
 * @return int
 */
function wu_get_transactional_sender_limit($site_id) {

	/**
	 * Filters the maximum number of active transactional senders per site.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $limit   The limit. Defaults to 5.
	 * @param int $site_id The site ID.
	 */
	$limit = (int) apply_filters('wu_transactional_sender_limit', 5, (int) $site_id);

	return max(1, $limit);
}

/**
 * Returns the local part suggested when a customer adds a new sender.
 *
 * @since n.e.x.t
 * @return string
 */
function wu_get_transactional_sender_suggested_local_part() {

	/**
	 * Filters the local part suggested when adding a new sender.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $local_part The suggested local part.
	 */
	return (string) apply_filters('wu_transactional_sender_suggested_local_part', 'support');
}

/**
 * Normalizes and validates the local part of a sender address.
 *
 * @since n.e.x.t
 *
 * @param string $local_part The raw local part.
 * @return string The normalized local part, or an empty string when invalid.
 */
function wu_sanitize_transactional_sender_local_part($local_part) {

	$local_part = strtolower(trim((string) $local_part));

	if (false !== strpos($local_part, '..')) {
		return '';
	}

	return preg_match('/^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?$/', $local_part) ? $local_part : '';
}

/**
 * Returns the stored sender records of a domain, keyed by lowercase address.
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain|false $domain The domain.
 * @return array<string, array>
 */
function wu_get_domain_transactional_senders($domain) {

	if ( ! $domain) {
		return [];
	}

	$records = $domain->get_meta(wu_get_transactional_senders_meta_key(), []);

	return is_array($records) ? $records : [];
}

/**
 * Flushes the cached verified sender list of a site.
 *
 * @since n.e.x.t
 *
 * @param int $site_id The site ID.
 * @return void
 */
function wu_flush_transactional_senders_cache($site_id) {

	wp_cache_delete('verified_' . (int) $site_id, 'wu_transactional_senders');
}

/**
 * Flushes the verified sender cache when a domain changes (for example when it is deactivated).
 *
 * @since n.e.x.t
 *
 * @param array $data   The saved data.
 * @param mixed $domain The saved domain.
 * @return void
 */
function wu_flush_transactional_senders_cache_on_domain_save($data, $domain) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter

	if ( ! $domain instanceof Domain) {
		return;
	}

	wu_flush_transactional_senders_cache((int) $domain->get_blog_id());

	foreach (wu_get_domain_transactional_senders($domain) as $record) {
		if (is_array($record) && ! empty($record['site_id'])) {
			wu_flush_transactional_senders_cache((int) $record['site_id']);
		}
	}
}

add_action('wu_domain_post_save', 'wu_flush_transactional_senders_cache_on_domain_save', 10, 2);

/**
 * Returns the IDs of domains that have at least one non-terminal sender.
 *
 * @since n.e.x.t
 * @return int[]
 */
function wu_get_pending_transactional_sender_domain_ids() {

	$ids = get_site_option('wu_transactional_senders_pending', []);

	return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
}

/**
 * Persists the sender records of a domain and keeps the derived state in sync.
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain $domain  The domain.
 * @param array                    $records The records, keyed by lowercase address.
 * @param int[]                    $extra_site_ids Additional site IDs whose caches must be flushed.
 * @return void
 */
function wu_save_domain_transactional_senders($domain, array $records, array $extra_site_ids = []) {

	$domain->update_meta(wu_get_transactional_senders_meta_key(), $records);

	$pending_statuses = wu_get_transactional_sender_pending_statuses();
	$has_pending      = false;
	$site_ids         = array_map('intval', $extra_site_ids);
	$site_ids[]       = (int) $domain->get_blog_id();

	foreach ($records as $record) {
		$site_ids[] = (int) ($record['site_id'] ?? 0);

		if (in_array($record['status'] ?? '', $pending_statuses, true)) {
			$has_pending = true;
		}
	}

	foreach (array_unique($site_ids) as $site_id) {
		wu_flush_transactional_senders_cache($site_id);
	}

	$pending   = wu_get_pending_transactional_sender_domain_ids();
	$domain_id = (int) $domain->get_id();

	if ($has_pending && ! in_array($domain_id, $pending, true)) {
		$pending[] = $domain_id;

		update_site_option('wu_transactional_senders_pending', $pending);
	} elseif ( ! $has_pending && in_array($domain_id, $pending, true)) {
		update_site_option('wu_transactional_senders_pending', array_values(array_diff($pending, [$domain_id])));
	}
}

/**
 * Creates (or re-activates) a sender record on a domain.
 *
 * This is the system-level writer: it performs no capability, limit or
 * ownership checks beyond requiring the domain to belong to `$site_id`.
 * Customer-facing code must go through wu_request_transactional_sender().
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain $domain  The domain the address belongs to.
 * @param string                   $address The full sender address.
 * @param string                   $status  The initial status.
 * @param bool                     $is_default Whether this sender is the site default.
 * @return array|\WP_Error The stored record, or WP_Error.
 */
function wu_register_transactional_sender_record($domain, $address, $status = 'requested', $is_default = false) {

	$address     = strtolower(trim((string) $address));
	$domain_name = strtolower((string) $domain->get_domain());
	$parts       = explode('@', $address);

	if (2 !== count($parts) || '' === $parts[0] || $parts[1] !== $domain_name) {
		return new \WP_Error('wu_transactional_sender_invalid_address', __('The sender address must belong to the selected domain.', 'ultimate-multisite'));
	}

	if ( ! in_array($status, wu_get_transactional_sender_statuses(), true)) {
		return new \WP_Error('wu_transactional_sender_invalid_status', __('Invalid sender status.', 'ultimate-multisite'));
	}

	$site_id  = (int) $domain->get_blog_id();
	$records  = wu_get_domain_transactional_senders($domain);
	$previous = $records[ $address ] ?? null;
	$old      = (is_array($previous) && ! empty($previous['status'])) ? (string) $previous['status'] : '';
	$now      = time();

	$extra_site_ids = (is_array($previous) && ! empty($previous['site_id'])) ? [(int) $previous['site_id']] : [];

	$records[ $address ] = [
		'address'     => $address,
		'local_part'  => $parts[0],
		'domain'      => $domain_name,
		'site_id'     => $site_id,
		'status'      => $status,
		'default'     => (bool) $is_default,
		'created_at'  => $now,
		'updated_at'  => $now,
		'verified_at' => 'verified' === $status ? $now : 0,
		'last_error'  => '',
	];

	wu_save_domain_transactional_senders($domain, $records, $extra_site_ids);

	if ($old !== $status) {
		/**
		 * Fires when a transactional sender changes status.
		 *
		 * The old status is an empty string when the sender is first created.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $address    The sender address.
		 * @param int    $site_id    The site ID.
		 * @param string $old_status requested|provisioning|pending_dns|verified|refused|removed (or '' for new senders).
		 * @param string $new_status requested|provisioning|pending_dns|verified|refused|removed.
		 */
		do_action('wu_transactional_sender_status_changed', $address, $site_id, $old, $status);
	}

	return $records[ $address ];
}

/**
 * Updates an existing sender record, firing the status action on transitions.
 *
 * Supported keys in `$changes`: status, default, last_error.
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain $domain  The domain holding the record.
 * @param string                   $address The sender address.
 * @param array                    $changes The changes to apply.
 * @return array|\WP_Error The updated record, or WP_Error.
 */
function wu_update_transactional_sender($domain, $address, array $changes) {

	$key     = strtolower((string) $address);
	$records = wu_get_domain_transactional_senders($domain);

	if ( ! isset($records[ $key ]) || ! is_array($records[ $key ])) {
		return new \WP_Error('wu_transactional_sender_not_found', __('Sender not found.', 'ultimate-multisite'));
	}

	$record     = $records[ $key ];
	$old_status = (string) ($record['status'] ?? '');
	$new_status = (string) ($changes['status'] ?? $old_status);

	if ( ! in_array($new_status, wu_get_transactional_sender_statuses(), true)) {
		return new \WP_Error('wu_transactional_sender_invalid_status', __('Invalid sender status.', 'ultimate-multisite'));
	}

	if (array_key_exists('default', $changes)) {
		$record['default'] = (bool) $changes['default'];
	}

	if (array_key_exists('last_error', $changes)) {
		$record['last_error'] = (string) $changes['last_error'];
	} elseif ($new_status !== $old_status) {
		$record['last_error'] = '';
	}

	if ($new_status !== $old_status && 'verified' === $new_status) {
		$record['verified_at'] = time();
	}

	if ('removed' === $new_status) {
		$record['default'] = false;
	}

	$record['status']     = $new_status;
	$record['updated_at'] = time();

	$records[ $key ] = $record;

	wu_save_domain_transactional_senders($domain, $records, [(int) ($record['site_id'] ?? 0)]);

	if ($new_status !== $old_status) {
		/** This action is documented in inc/functions/transactional-senders.php */
		do_action('wu_transactional_sender_status_changed', $record['address'], (int) $record['site_id'], $old_status, $new_status);
	}

	return $record;
}

/**
 * Returns every sender stored for a site, across all of its mapped domains.
 *
 * Records stored by a different site (for example after a domain transfer)
 * are ignored.
 *
 * @since n.e.x.t
 *
 * @param int  $site_id         The site ID.
 * @param bool $include_removed Whether to include removed senders.
 * @return array[] List of records, each with extra `domain_id` and `domain_active` keys.
 */
function wu_get_site_transactional_senders($site_id, $include_removed = false) {

	$site_id = (int) $site_id;
	$result  = [];

	if ($site_id <= 0) {
		return $result;
	}

	$domains = wu_get_domains(
		[
			'blog_id' => $site_id,
			'number'  => -1,
		]
	);

	foreach ((array) $domains as $domain) {
		foreach (wu_get_domain_transactional_senders($domain) as $record) {
			if ( ! is_array($record) || (int) ($record['site_id'] ?? 0) !== $site_id) {
				continue;
			}

			if ( ! $include_removed && 'removed' === ($record['status'] ?? '')) {
				continue;
			}

			$record['domain_id']     = (int) $domain->get_id();
			$record['domain_active'] = (bool) $domain->is_active();

			$result[] = $record;
		}
	}

	usort(
		$result,
		function ($a, $b) {

			$by_date = ((int) ($a['created_at'] ?? 0)) <=> ((int) ($b['created_at'] ?? 0));

			return 0 !== $by_date ? $by_date : strcmp((string) $a['address'], (string) $b['address']);
		}
	);

	return $result;
}

/**
 * Returns the verified transactional senders a site may use.
 *
 * Only senders whose provider-side approved sender and DKIM were ACTIVE when
 * last checked, and whose domain is an active mapping of the site, are returned.
 * Exactly one entry has `default` set when the list is not empty.
 *
 * @since n.e.x.t
 *
 * @param int $site_id The site ID.
 * @return array<int, array{address: string, domain: string, default: bool}>
 */
function wu_get_verified_transactional_senders(int $site_id): array {

	$cache_key = 'verified_' . $site_id;
	$cached    = wp_cache_get($cache_key, 'wu_transactional_senders', false, $found);

	if ($found && is_array($cached)) {
		return $cached;
	}

	$senders = [];

	foreach (wu_get_site_transactional_senders($site_id) as $record) {
		if ('verified' !== ($record['status'] ?? '') || empty($record['domain_active'])) {
			continue;
		}

		$senders[] = [
			'address' => (string) $record['address'],
			'domain'  => (string) $record['domain'],
			'default' => ! empty($record['default']),
		];
	}

	$default_index = 0;

	foreach ($senders as $index => $sender) {
		if ($sender['default']) {
			$default_index = $index;

			break;
		}
	}

	foreach ($senders as $index => $sender) {
		$senders[ $index ]['default'] = ($index === $default_index);
	}

	wp_cache_set($cache_key, $senders, 'wu_transactional_senders', HOUR_IN_SECONDS);

	return $senders;
}

/**
 * Requests a new sender on behalf of a site owner.
 *
 * Enforces that the address belongs to an active mapped domain of the site
 * and that the per-site limit is respected. Provisioning is delegated to the
 * provider through the `wu_transactional_sender_requested` action.
 *
 * @since n.e.x.t
 *
 * @param int    $site_id    The site ID.
 * @param string $local_part The local part (before the @).
 * @param int    $domain_id  The ID of the mapped domain to use.
 * @return array|\WP_Error The stored record, or WP_Error.
 */
function wu_request_transactional_sender($site_id, $local_part, $domain_id) {

	$site_id = (int) $site_id;

	if ( ! wu_transactional_senders_enabled()) {
		return new \WP_Error('wu_transactional_sender_unavailable', __('Transactional sender management is not available.', 'ultimate-multisite'));
	}

	$local_part = wu_sanitize_transactional_sender_local_part($local_part);

	if ('' === $local_part) {
		return new \WP_Error('wu_transactional_sender_invalid_address', __('Enter a valid sender name, such as "office" or "support".', 'ultimate-multisite'));
	}

	$domain = wu_get_domain((int) $domain_id);

	if ( ! $domain || (int) $domain->get_blog_id() !== $site_id || ! $domain->is_active()) {
		return new \WP_Error('wu_transactional_sender_foreign_domain', __('You can only add senders at the active domains mapped to this site.', 'ultimate-multisite'));
	}

	wu_revoke_stale_transactional_senders($domain);

	$address  = $local_part . '@' . strtolower((string) $domain->get_domain());
	$existing = wu_get_domain_transactional_senders($domain);

	if (isset($existing[ $address ]) && 'removed' !== ($existing[ $address ]['status'] ?? '')) {
		return new \WP_Error('wu_transactional_sender_exists', __('This sender already exists.', 'ultimate-multisite'));
	}

	$current     = wu_get_site_transactional_senders($site_id);
	$has_default = false;

	foreach ($current as $record) {
		if ( ! empty($record['default'])) {
			$has_default = true;
		}
	}

	if (count($current) >= wu_get_transactional_sender_limit($site_id)) {
		return new \WP_Error(
			'wu_transactional_sender_limit',
			sprintf(
				/* translators: %d is the maximum number of senders. */
				__('You can have at most %d senders. Remove one before adding another.', 'ultimate-multisite'),
				wu_get_transactional_sender_limit($site_id)
			)
		);
	}

	$record = wu_register_transactional_sender_record($domain, $address, 'requested', ! $has_default);

	if (is_wp_error($record)) {
		return $record;
	}

	/**
	 * Fires after a sender was requested and stored with the `requested` status.
	 *
	 * Providers hook here to create the approved sender and start verification.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                   $address The sender address.
	 * @param int                      $site_id The site ID.
	 * @param \WP_Ultimo\Models\Domain $domain  The domain the sender belongs to.
	 */
	do_action('wu_transactional_sender_requested', $address, $site_id, $domain);

	$latest = wu_get_domain_transactional_senders(wu_get_domain($domain->get_id()));

	return $latest[ $address ] ?? $record;
}

/**
 * Finds the domain and record of one of a site's senders.
 *
 * @since n.e.x.t
 *
 * @param int    $site_id The site ID.
 * @param string $address The sender address.
 * @return array{0: \WP_Ultimo\Models\Domain, 1: array}|null
 */
function wu_find_site_transactional_sender($site_id, $address) {

	$site_id = (int) $site_id;
	$address = strtolower(trim((string) $address));

	foreach ((array) wu_get_domains(
		[
			'blog_id' => $site_id,
			'number'  => -1,
		]
		) as $domain) {
		$records = wu_get_domain_transactional_senders($domain);

		if (isset($records[ $address ]) && (int) ($records[ $address ]['site_id'] ?? 0) === $site_id && 'removed' !== ($records[ $address ]['status'] ?? '')) {
			return [$domain, $records[ $address ]];
		}
	}

	return null;
}

/**
 * Marks a sender of a site as the default one.
 *
 * @since n.e.x.t
 *
 * @param int    $site_id The site ID.
 * @param string $address The sender address.
 * @return true|\WP_Error
 */
function wu_set_default_transactional_sender($site_id, $address) {

	$found = wu_find_site_transactional_sender($site_id, $address);

	if ( ! $found || in_array($found[1]['status'] ?? '', ['refused', 'removed'], true)) {
		return new \WP_Error('wu_transactional_sender_not_found', __('Sender not found.', 'ultimate-multisite'));
	}

	foreach (wu_get_site_transactional_senders($site_id) as $record) {
		$should_be_default = strtolower((string) $record['address']) === strtolower((string) $address);

		if ( ! $should_be_default && empty($record['default'])) {
			continue;
		}

		$domain = wu_get_domain($record['domain_id']);

		if ($domain) {
			wu_update_transactional_sender($domain, $record['address'], ['default' => $should_be_default]);
		}
	}

	return true;
}

/**
 * Removes a sender from a site.
 *
 * @since n.e.x.t
 *
 * @param int    $site_id The site ID.
 * @param string $address The sender address.
 * @return true|\WP_Error
 */
function wu_remove_transactional_sender($site_id, $address) {

	$found = wu_find_site_transactional_sender($site_id, $address);

	if ( ! $found) {
		return new \WP_Error('wu_transactional_sender_not_found', __('Sender not found.', 'ultimate-multisite'));
	}

	$was_default = ! empty($found[1]['default']);
	$result      = wu_update_transactional_sender($found[0], $found[1]['address'], ['status' => 'removed']);

	if (is_wp_error($result)) {
		return $result;
	}

	if ($was_default) {
		// Promote the best remaining sender so the site keeps a default.
		$remaining = wu_get_site_transactional_senders($site_id);
		$promote   = null;

		foreach ($remaining as $record) {
			if ('verified' === $record['status']) {
				$promote = $record;

				break;
			}

			$promote = $promote ?: $record;
		}

		if ($promote) {
			wu_set_default_transactional_sender($site_id, $promote['address']);
		}
	}

	return true;
}

/**
 * Marks as removed every sender of a domain that belongs to another site.
 *
 * Domain transfers keep the domain row (and its meta) but change the owning
 * site, so records written for the previous owner must stop being honoured.
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain $domain The domain.
 * @return int Number of revoked senders.
 */
function wu_revoke_stale_transactional_senders($domain) {

	$revoked = 0;

	foreach (wu_get_domain_transactional_senders($domain) as $record) {
		if ( ! is_array($record) || 'removed' === ($record['status'] ?? '')) {
			continue;
		}

		if ((int) ($record['site_id'] ?? 0) !== (int) $domain->get_blog_id()) {
			wu_update_transactional_sender($domain, $record['address'], ['status' => 'removed']);

			++$revoked;
		}
	}

	return $revoked;
}

/**
 * Marks as removed every sender of a domain.
 *
 * @since n.e.x.t
 *
 * @param \WP_Ultimo\Models\Domain $domain The domain.
 * @return int Number of removed senders.
 */
function wu_revoke_domain_transactional_senders($domain) {

	$removed = 0;

	foreach (wu_get_domain_transactional_senders($domain) as $record) {
		if ( ! is_array($record) || 'removed' === ($record['status'] ?? '')) {
			continue;
		}

		wu_update_transactional_sender($domain, $record['address'], ['status' => 'removed']);

		++$removed;
	}

	return $removed;
}
