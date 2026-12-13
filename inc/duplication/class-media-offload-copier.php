<?php
/**
 * Copies offloaded media into a duplicated site's own storage location.
 *
 * @package WP_Ultimo
 * @subpackage Duplication
 * @since n.e.x.t
 */

namespace WP_Ultimo\Duplication;

use Psr\Log\LogLevel;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Orchestrates the media-offload adapters registered through the
 * `wu_duplicate_media_adapters` filter.
 *
 * MUCD_Files::copy_files() copies only the template's local uploads folder, so
 * the cloned attachments of an offloaded template keep pointing at the
 * template's remote objects. This step asks each adapter to copy those objects
 * to the new site's location and then rewrites media URLs that the copy moved.
 *
 * The step runs independently of the template file copying setting, so hosts
 * that copy media remotely can turn local file copying off and avoid a
 * duplicate of the uploads folder in every clone. The URL prefix rewrite runs
 * in both modes.
 *
 * The step never aborts a duplication: failures are logged and summarized in
 * the returned WP_Error. With no adapter registered it does nothing.
 *
 * @since n.e.x.t
 */
class Media_Offload_Copier {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Attachment meta holding the blog ID an attachment was already copied for.
	 *
	 * Makes a second run on the same site a no-op. A clone of a clone inherits
	 * the value of its template, which differs from its own blog ID.
	 */
	public const COPIED_META = '_wu_media_offload_copied_to';

	/**
	 * Attachment meta holding the attachment's URL before its copy started.
	 *
	 * Written before the adapter runs and removed once the attachment is marked
	 * as copied. If a run stops after the adapter moved the attachment but
	 * before its prefix was stored, the next run recovers the rewrite by
	 * comparing the current URL with this one, without asking the adapters.
	 * The value carries the destination blog ID, so a clone ignores the copy
	 * it inherits from its template.
	 */
	public const SOURCE_URL_META = '_wu_media_offload_source_url';

	/**
	 * Destination option holding the URL prefixes copied media moved from and to
	 * whose rewrite has not been applied yet.
	 *
	 * Written before an attachment is marked as copied, so a run that stops
	 * before the rewrite leaves the prefixes for the next run to apply.
	 */
	public const PENDING_REWRITES_OPTION = 'wu_media_offload_pending_rewrites';

	/**
	 * Attachments loaded per query.
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Copy the offloaded media of a template into the duplicated site.
	 *
	 * Idempotent and resumable: attachments already copied for the destination
	 * are skipped, and a failed attachment is retried by the next run.
	 *
	 * A moved URL prefix is rewritten only when no attachment that kept its
	 * source location (failed or not claimed by any adapter) still lives under
	 * it, so content never points at objects that were not copied. Deferred
	 * prefixes are kept and applied by a later run.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @return true|\WP_Error True when nothing failed, a WP_Error summarizing the failed attachments otherwise.
	 */
	public function copy_media($from_blog_id, $to_blog_id) {

		$from_blog_id = (int) $from_blog_id;
		$to_blog_id   = (int) $to_blog_id;

		if ($from_blog_id < 1 || $to_blog_id < 1 || $from_blog_id === $to_blog_id) {
			return true;
		}

		$adapters = $this->get_adapters($from_blog_id, $to_blog_id);

		if (empty($adapters)) {
			return true;
		}

		switch_to_blog($to_blog_id);

		try {
			$summary = $this->process_attachments($adapters, $from_blog_id, $to_blog_id);

			$this->apply_pending_rewrites($summary['kept_urls'], $to_blog_id);
		} finally {
			restore_current_blog();
		}

		if (empty($summary['failures'])) {
			return true;
		}

		foreach ($summary['failures'] as $attachment_id => $reason) {
			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copying offloaded media of template %d failed for attachment %d: %s', $to_blog_id, $from_blog_id, $attachment_id, $reason),
				LogLevel::WARNING
			);
		}

		return new \WP_Error(
			'media_offload_copy_failed',
			sprintf(
				// translators: %d is the number of attachments that could not be copied.
				__('%d offloaded attachments could not be copied to the new site.', 'ultimate-multisite'),
				count($summary['failures'])
			),
			['failures' => $summary['failures']]
		);
	}

	/**
	 * Get the usable adapters.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @return object[] Objects exposing supports() and copy().
	 */
	public function get_adapters(int $from_blog_id, int $to_blog_id): array {

		/**
		 * Register media-offload adapters used when a site is duplicated.
		 *
		 * Each adapter implements \WP_Ultimo\Duplication\Media_Offload_Adapter
		 * (or at least its supports() and copy() methods). Adapters run
		 * whether or not the "Copy Media on Template Duplication" setting is
		 * enabled: hosts that copy objects remotely can turn template file
		 * copying off. Adapters that need the local files (such as
		 * Local_Reoffload_Adapter) skip attachments whose file is missing.
		 *
		 * @since n.e.x.t
		 * @param object[] $adapters     Registered adapters.
		 * @param int      $from_blog_id Template blog ID.
		 * @param int      $to_blog_id   Destination blog ID.
		 */
		$adapters = apply_filters('wu_duplicate_media_adapters', [], $from_blog_id, $to_blog_id);

		if ( ! is_array($adapters)) {
			return [];
		}

		return array_values(
			array_filter(
				$adapters,
				fn($adapter) => is_object($adapter) && method_exists($adapter, 'supports') && method_exists($adapter, 'copy')
			)
		);
	}

	/**
	 * Run the adapters over every attachment of the current (destination) blog.
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters     Usable adapters.
	 * @param int      $from_blog_id Template blog ID.
	 * @param int      $to_blog_id   Destination blog ID.
	 * @return array{failures: array<int,string>, kept_urls: string[]}
	 *         kept_urls: scheme-less URLs of attachments that failed or that no
	 *         adapter claimed, which must keep resolving after the rewrite.
	 */
	protected function process_attachments(array $adapters, int $from_blog_id, int $to_blog_id): array {

		global $wpdb;

		$failures  = [];
		$kept_urls = [];
		$last_id   = 0;

		do {
			// Keyset pagination keeps memory flat and is unaffected by the meta writes below.
			$attachment_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$last_id,
					self::BATCH_SIZE
				)
			);

			foreach ($attachment_ids as $attachment_id) {
				$attachment_id = (int) $attachment_id;
				$last_id       = $attachment_id;

				if ((int) get_post_meta($attachment_id, self::COPIED_META, true) === $to_blog_id) {
					continue;
				}

				$result = $this->copy_attachment($adapters, $from_blog_id, $to_blog_id, $attachment_id);

				if (true === $result) {
					continue;
				}

				/*
				 * Moved by an earlier run that stopped before marking it as copied.
				 * Checked only when no adapter claims it: a moved attachment is
				 * usually no longer claimed, while an adapter that still claims one
				 * keeps its own retry state and runs again above.
				 */
				if (null === $result && $this->recover_moved_attachment($attachment_id, $to_blog_id)) {
					continue;
				}

				if (is_wp_error($result)) {
					$failures[ $attachment_id ] = $result->get_error_code() . ': ' . $result->get_error_message();
				}

				/*
				 * Failed or unclaimed: its references must keep resolving. Keep its
				 * current URL and, if the adapter moved it before failing, the URL
				 * its references still use (recovered by the next run).
				 */
				$urls = [
					(string) wp_get_attachment_url($attachment_id),
					$this->get_recorded_source_url($attachment_id, $to_blog_id),
				];

				foreach ($urls as $url) {
					$url = self::strip_scheme($url);

					if ('' !== $url) {
						$kept_urls[] = $url;
					}
				}
			}

			$fetched = count($attachment_ids);
		} while ($fetched >= self::BATCH_SIZE);

		return [
			'failures'  => $failures,
			'kept_urls' => $kept_urls,
		];
	}

	/**
	 * Let the first adapter that claims the attachment copy it.
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters      Usable adapters.
	 * @param int      $from_blog_id  Template blog ID.
	 * @param int      $to_blog_id    Destination blog ID.
	 * @param int      $attachment_id Attachment ID (identical in the template and the clone).
	 * @return true|\WP_Error|null True once copied, an error, or null when no adapter claims it.
	 */
	protected function copy_attachment(array $adapters, int $from_blog_id, int $to_blog_id, int $attachment_id) {

		try {
			$adapter = $this->find_adapter($adapters, $attachment_id);

			if (null === $adapter) {
				return null;
			}

			/*
			 * Record the URL the clone's references use before the adapter runs,
			 * so a later run can recover the rewrite if this one stops after the
			 * adapter moved the attachment. A retry keeps the first record: an
			 * attempt that moved the attachment and then failed already changed
			 * its current URL.
			 */
			$url_before = $this->get_recorded_source_url($attachment_id, $to_blog_id);

			if ('' === $url_before) {
				/*
				 * Let the adapter repair malformed meta inherited from the template
				 * (such as a missing trailing slash) so the recorded URL is well formed.
				 */
				if (method_exists($adapter, 'prepare')) {
					$adapter->prepare($attachment_id);
				}

				$url_before = (string) wp_get_attachment_url($attachment_id);

				update_post_meta(
					$attachment_id,
					self::SOURCE_URL_META,
					[
						'blog' => $to_blog_id,
						'url'  => $url_before,
					]
				);
			}

			$result = $adapter->copy($from_blog_id, $to_blog_id, $attachment_id, $attachment_id);
		} catch (\Throwable $exception) {
			return new \WP_Error('media_offload_adapter_exception', $exception->getMessage());
		}

		if (is_wp_error($result)) {
			return $result;
		}

		if (true !== $result) {
			return new \WP_Error('media_offload_unexpected_result', __('The adapter did not report success.', 'ultimate-multisite'));
		}

		$prefix = self::get_moved_prefix((string) $url_before, (string) wp_get_attachment_url($attachment_id));

		// Persist the rewrite first: once the marker is set, a retry skips this attachment.
		if ($prefix) {
			$this->add_pending_rewrite($prefix['from'], $prefix['to']);
		}

		update_post_meta($attachment_id, self::COPIED_META, $to_blog_id);
		delete_post_meta($attachment_id, self::SOURCE_URL_META);

		return true;
	}

	/**
	 * Get the URL an attachment had before an unfinished copy to the current blog.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID.
	 * @param int $to_blog_id    Destination blog ID (the current blog).
	 * @return string The recorded URL, or '' when there is no record for this blog.
	 */
	protected function get_recorded_source_url(int $attachment_id, int $to_blog_id): string {

		$record = get_post_meta($attachment_id, self::SOURCE_URL_META, true);

		if ( ! is_array($record) || (int) ($record['blog'] ?? 0) !== $to_blog_id) {
			return '';
		}

		return (string) ($record['url'] ?? '');
	}

	/**
	 * Finish an attachment an earlier run moved but did not mark as copied.
	 *
	 * Compares the current URL with the one recorded before that run's copy,
	 * independent of the adapters: once moved, an adapter may no longer claim
	 * the attachment. Stores the moved prefix, then marks it as copied.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID.
	 * @param int $to_blog_id    Destination blog ID (the current blog).
	 * @return bool True when the attachment was recovered.
	 */
	protected function recover_moved_attachment(int $attachment_id, int $to_blog_id): bool {

		$url_before = $this->get_recorded_source_url($attachment_id, $to_blog_id);

		if ('' === $url_before) {
			return false;
		}

		$prefix = self::get_moved_prefix($url_before, (string) wp_get_attachment_url($attachment_id));

		if (null === $prefix) {
			return false;
		}

		$this->add_pending_rewrite($prefix['from'], $prefix['to']);

		update_post_meta($attachment_id, self::COPIED_META, $to_blog_id);
		delete_post_meta($attachment_id, self::SOURCE_URL_META);

		return true;
	}

	/**
	 * Remember a moved URL prefix for the current (destination) blog.
	 *
	 * @since n.e.x.t
	 * @param string $from Old prefix, without scheme.
	 * @param string $to   New prefix, without scheme.
	 * @return void
	 */
	protected function add_pending_rewrite(string $from, string $to): void {

		$pending = self::get_pending_rewrites();

		if (($pending[ $from ] ?? null) === $to) {
			return;
		}

		$pending[ $from ] = $to;

		self::save_pending_rewrites($pending);
	}

	/**
	 * Get the moved URL prefixes of the current blog that were not rewritten yet.
	 *
	 * @since n.e.x.t
	 * @return array<string,string> Old prefix => new prefix, without scheme.
	 */
	public static function get_pending_rewrites(): array {

		$stored  = get_option(self::PENDING_REWRITES_OPTION, '');
		$decoded = is_string($stored) && '' !== $stored ? json_decode((string) base64_decode($stored, true), true) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		// A clone inherits its template's option: only the blog that wrote it may use it.
		if ( ! is_array($decoded) || (int) ($decoded['blog'] ?? 0) !== get_current_blog_id() || ! is_array($decoded['map'] ?? null)) {
			return [];
		}

		return array_filter($decoded['map'], fn($to, $from) => is_string($from) && is_string($to) && '' !== $from, ARRAY_FILTER_USE_BOTH);
	}

	/**
	 * Store the pending prefixes of the current blog, or delete the option when none are left.
	 *
	 * The value is base64-encoded JSON so the prefix rewrite, which scans the
	 * options table for the very same strings, cannot alter it.
	 *
	 * @since n.e.x.t
	 * @param array<string,string> $pending Old prefix => new prefix.
	 * @return void
	 */
	protected static function save_pending_rewrites(array $pending): void {

		if (empty($pending)) {
			delete_option(self::PENDING_REWRITES_OPTION);

			return;
		}

		$value = [
			'blog' => get_current_blog_id(),
			'map'  => $pending,
		];

		update_option(self::PENDING_REWRITES_OPTION, base64_encode((string) wp_json_encode($value)), false); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Rewrite the pending prefixes no kept attachment depends on, and forget them.
	 *
	 * A prefix stays pending while an attachment that kept its location
	 * (failed or unclaimed) has a URL under it: rewriting it would point that
	 * attachment's references at an object that does not exist.
	 *
	 * @since n.e.x.t
	 * @param string[] $kept_urls  Scheme-less URLs that must keep resolving.
	 * @param int      $to_blog_id Destination blog ID (the current blog).
	 * @return void
	 */
	protected function apply_pending_rewrites(array $kept_urls, int $to_blog_id): void {

		$pending = self::get_pending_rewrites();
		$ready   = [];

		foreach ($pending as $from => $to) {
			foreach ($kept_urls as $url) {
				if (str_starts_with($url, $from)) {
					continue 2;
				}
			}

			$ready[ $from ] = $to;
		}

		if (empty($ready)) {
			return;
		}

		$this->rewrite_urls($ready, $to_blog_id);

		// Forget only what was rewritten; deferred prefixes stay for the next run.
		self::save_pending_rewrites(array_diff_key(self::get_pending_rewrites(), $ready));
	}

	/**
	 * Remove the scheme from a URL, the form the moved prefixes use.
	 *
	 * @since n.e.x.t
	 * @param string $url URL.
	 * @return string
	 */
	protected static function strip_scheme(string $url): string {

		return (string) preg_replace('#^(?:https?:)?//#', '', $url);
	}

	/**
	 * Find the first adapter claiming an attachment.
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters      Usable adapters.
	 * @param int      $attachment_id Attachment ID.
	 * @return object|null
	 */
	protected function find_adapter(array $adapters, int $attachment_id) {

		foreach ($adapters as $adapter) {
			if ($adapter->supports($attachment_id)) {
				return $adapter;
			}
		}

		return null;
	}

	/**
	 * Get the URL prefix an attachment moved from and to.
	 *
	 * Drops the trailing directories both URLs share (such as the upload
	 * year/month), keeping a trailing slash so `sites/2/` never matches
	 * `sites/25/`.
	 *
	 * @since n.e.x.t
	 * @param string $url_before Attachment URL before the copy.
	 * @param string $url_after  Attachment URL after the copy.
	 * @return array{from: string, to: string}|null Null when the URL did not move.
	 */
	public static function get_moved_prefix(string $url_before, string $url_after): ?array {

		if ('' === $url_before || '' === $url_after || $url_before === $url_after) {
			return null;
		}

		$before = explode('/', preg_replace('#^https?://#', '', dirname($url_before)));
		$after  = explode('/', preg_replace('#^https?://#', '', dirname($url_after)));

		$shared = min(count($before), count($after)) - 1;

		// Keep at least one differing leading segment.
		while ($shared > 0 && end($before) === end($after)) {
			array_pop($before);
			array_pop($after);

			--$shared;
		}

		$from = implode('/', $before) . '/';
		$to   = implode('/', $after) . '/';

		if ($from === $to) {
			return null;
		}

		/*
		 * The prefix must turn the old URL into the new one exactly. A malformed
		 * old URL (for example a missing slash before the file name) otherwise
		 * yields a prefix that is too short, and rewriting it would corrupt
		 * unrelated URLs such as `sites/<template>/` into `sites/<clone>/<template>/`.
		 * Skipping the rewrite is safe: the old objects still exist.
		 */
		$old = self::strip_scheme($url_before);
		$new = self::strip_scheme($url_after);

		if ( ! str_starts_with($old, $from) || $to . substr($old, strlen($from)) !== $new) {
			return null;
		}

		return [
			'from' => $from,
			'to'   => $to,
		];
	}

	/**
	 * Replace the moved URL prefixes in the destination site's content.
	 *
	 * Uses the same replacement primitive and table/field list as
	 * MUCD_Data::db_update_data() (which applies `mucd_string_to_replace`), so
	 * options such as the WooCommerce placeholder URL, site icon, custom logo and
	 * theme mods follow the attachment to its new location. Attachment IDs stored
	 * in options need no rewrite: the clone keeps the template's attachment IDs.
	 *
	 * @since n.e.x.t
	 * @param array<string,string> $url_map     Old prefix => new prefix, without scheme.
	 * @param int                  $to_blog_id  Destination blog ID.
	 * @return void
	 */
	protected function rewrite_urls(array $url_map, int $to_blog_id): void {

		global $wpdb;

		// Defines MUCD_Data and MUCD_Option; a no-op when already loaded.
		require_once WP_ULTIMO_PLUGIN_DIR . '/inc/duplication/duplicate.php';

		$prefix = $wpdb->get_blog_prefix($to_blog_id);

		foreach ($url_map as $from => $to) {
			$replacements = [
				$from                          => $to,
				str_replace('/', '\\/', $from) => str_replace('/', '\\/', $to),
			];

			foreach (\MUCD_Option::get_fields_to_update() as $table => $fields) {
				foreach ($replacements as $from_string => $to_string) {
					\MUCD_Data::update_as_warning($prefix . $table, $fields, $from_string, $to_string, (string) $table);
				}
			}
		}

		$this->invalidate_rewritten_caches(array_values($url_map));
	}

	/**
	 * Drop the current blog's object caches of rows that now hold a new prefix.
	 *
	 * The rewrite writes straight to the database, so cached options, posts and
	 * post meta would otherwise keep serving the old URLs to the rest of the
	 * request (and, with a persistent object cache, to later requests).
	 *
	 * @since n.e.x.t
	 * @param string[] $new_prefixes New prefixes, without scheme.
	 * @return void
	 */
	protected function invalidate_rewritten_caches(array $new_prefixes): void {

		global $wpdb;

		wp_cache_delete('alloptions', 'options');
		wp_cache_delete('notoptions', 'options');

		foreach ($new_prefixes as $to) {
			foreach ([$to, str_replace('/', '\\/', $to)] as $needle) {
				$like = '%' . $wpdb->esc_like($needle) . '%';

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$option_names  = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s", $like));
				$post_ids      = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s OR guid LIKE %s", $like, $like));
				$meta_post_ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like));
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				foreach ($option_names as $option_name) {
					wp_cache_delete($option_name, 'options');
				}

				foreach ($post_ids as $post_id) {
					clean_post_cache((int) $post_id);
				}

				foreach ($meta_post_ids as $post_id) {
					wp_cache_delete((int) $post_id, 'post_meta');
				}
			}
		}
	}
}
