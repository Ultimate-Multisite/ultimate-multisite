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
	 * Destination option holding the state of a deferred (background) copy.
	 *
	 * Keys: blog, from_blog, state (pending, running, done, failed), queued_at,
	 * started_at, finished_at, elapsed, passes, attempts, cursor, copied, failed,
	 * failures. A clone inherits its template's option: only the blog named in
	 * `blog` may use it.
	 */
	public const STATUS_OPTION = 'wu_media_offload_status';

	/**
	 * Action Scheduler hook of the deferred copy; arguments: template and destination blog IDs.
	 */
	public const ASYNC_HOOK = 'wu_async_copy_offloaded_media';

	/**
	 * Attachments loaded per query.
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Attachments handed to an adapter's copy_attachments() at once.
	 */
	private const COPY_CHUNK_SIZE = 25;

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
	 * When `wu_duplicate_media_async` returns true, the copy is deferred to a
	 * background job (see run_async_pass()) and this returns true at once; the
	 * clone keeps serving the template's objects until its copy is done.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @return true|\WP_Error True when nothing failed (or the copy was deferred), a WP_Error summarizing the failed attachments otherwise.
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

		/**
		 * Whether to copy offloaded media in a background job instead of during the duplication.
		 *
		 * Off by default. The background job copies in bounded passes, retries
		 * failed attachments with backoff and records its progress in the
		 * destination's `wu_media_offload_status` option. Needs Action Scheduler.
		 *
		 * @since n.e.x.t
		 * @param bool $async        Whether to defer the copy.
		 * @param int  $from_blog_id Template blog ID.
		 * @param int  $to_blog_id   Destination blog ID.
		 */
		if (apply_filters('wu_duplicate_media_async', false, $from_blog_id, $to_blog_id) && $this->schedule_async_copy($from_blog_id, $to_blog_id)) {
			return true;
		}

		switch_to_blog($to_blog_id);

		try {
			$summary = $this->process_attachments($adapters, $from_blog_id, $to_blog_id);

			$rewrite_failures = $this->apply_pending_rewrites($summary['kept_urls'], $to_blog_id);
		} finally {
			restore_current_blog();
		}

		$result = null;

		foreach ($summary['failures'] as $attachment_id => $reason) {
			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copying offloaded media of template %d failed for attachment %d: %s', $to_blog_id, $from_blog_id, $attachment_id, $reason),
				LogLevel::WARNING
			);
		}

		if ( ! empty($summary['failures'])) {
			$result = new \WP_Error(
				'media_offload_copy_failed',
				sprintf(
					// translators: %d is the number of attachments that could not be copied.
					__('%d offloaded attachments could not be copied to the new site.', 'ultimate-multisite'),
					count($summary['failures'])
				),
				['failures' => $summary['failures']]
			);
		}

		if ( ! empty($rewrite_failures)) {
			foreach ($rewrite_failures as $from => $to) {
				wu_log_add(
					'site-duplication',
					sprintf('Site %d: rewriting the copied media URL prefix from %s to %s failed and remains pending.', $to_blog_id, $from, $to),
					LogLevel::WARNING
				);
			}

			if (null === $result) {
				$result = new \WP_Error();
			}

			$result->add(
				'media_offload_rewrite_failed',
				sprintf(
					// translators: %d is the number of URL prefixes that could not be rewritten.
					__('%d copied media URL prefixes could not be rewritten and will be retried.', 'ultimate-multisite'),
					count($rewrite_failures)
				),
				['failures' => $rewrite_failures]
			);
		}

		return $result ?? true;
	}

	/**
	 * Record a pending background copy on the destination and queue its first pass.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @return bool False when the job could not be queued: the caller then copies right away.
	 */
	protected function schedule_async_copy(int $from_blog_id, int $to_blog_id): bool {

		if ( ! function_exists('as_enqueue_async_action') || ! function_exists('wu_enqueue_async_action')) {
			return false;
		}

		$queued_at = time();

		switch_to_blog($to_blog_id);

		try {
			self::save_status(
				[
					'from_blog'   => $from_blog_id,
					'state'       => 'pending',
					'queued_at'   => $queued_at,
					'started_at'  => 0,
					'finished_at' => 0,
					'elapsed'     => 0,
					'passes'      => 0,
					'attempts'    => 0,
					'cursor'      => 0,
					'copied'      => 0,
					'failed'      => 0,
					'failures'    => [],
				]
			);

			// The worker needs this record; without it, copy now instead.
			$saved = self::get_status();
			$saved = 'pending' === ($saved['state'] ?? '') && (int) ($saved['queued_at'] ?? 0) === $queued_at;
		} finally {
			restore_current_blog();
		}

		$queued = $saved && $this->queue_async_pass($from_blog_id, $to_blog_id, 0) > 0;

		if ( ! $queued) {
			switch_to_blog($to_blog_id);
			delete_option(self::STATUS_OPTION);
			restore_current_blog();
		}

		return $queued;
	}

	/**
	 * Queue the next pass of a background copy.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @param int $delay        Seconds to wait; 0 runs as soon as possible.
	 * @return int Action ID, 0 when nothing was queued (also when the scheduler threw).
	 */
	protected function queue_async_pass(int $from_blog_id, int $to_blog_id, int $delay): int {

		global $_wp_switched_stack;

		$args  = [
			'from_blog' => $from_blog_id,
			'to_blog'   => $to_blog_id,
		];
		$depth = is_array($_wp_switched_stack) ? count($_wp_switched_stack) : 0;

		try {
			if ($delay > 0) {
				return (int) wu_schedule_single_action(time() + $delay, self::ASYNC_HOOK, $args, 'wu_media_offload');
			}

			return (int) wu_enqueue_async_action(self::ASYNC_HOOK, $args, 'wu_media_offload');
		} catch (\Throwable $exception) {
			// wu_switch_blog_and_run() does not restore the blog when its callback throws.
			while (is_array($_wp_switched_stack) && isset($_wp_switched_stack[ $depth ])) {
				restore_current_blog();
			}

			return 0;
		}
	}

	/**
	 * Give up a background copy whose next pass could not be queued.
	 *
	 * Keeps the cursor, so the copy can resume if it is queued again; the clone
	 * keeps serving the objects it was not given yet.
	 *
	 * @since n.e.x.t
	 * @param array $status       Current status (destination blog is current).
	 * @param int   $from_blog_id Template blog ID.
	 * @param int   $to_blog_id   Destination blog ID.
	 * @return void
	 */
	protected function fail_unscheduled(array $status, int $from_blog_id, int $to_blog_id): void {

		$status['state']       = 'failed';
		$status['finished_at'] = time();
		$status['elapsed']     = $status['finished_at'] - (int) ($status['queued_at'] ?? 0);
		$status['failures'][0] = 'media_offload_schedule_failed: The next background pass could not be queued.';

		self::save_status($status);

		wu_log_add(
			'site-duplication',
			sprintf('Site %d: the background copy of the offloaded media of template %d stopped: its next pass could not be queued (cursor %d).', $to_blog_id, $from_blog_id, (int) ($status['cursor'] ?? 0)),
			LogLevel::ERROR
		);
	}

	/**
	 * Run one bounded pass of a background copy (the ASYNC_HOOK handler).
	 *
	 * Copies attachments until the time budget is used, then queues the next
	 * pass from where it stopped. URL prefixes are rewritten only after a pass
	 * examined every attachment: an attachment a partial pass has not reached
	 * yet may still live under a moved prefix. Failed attachments are retried
	 * with backoff up to the maximum number of attempts, then logged.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog_id Template blog ID.
	 * @param int $to_blog_id   Destination blog ID.
	 * @return void
	 */
	public function run_async_pass($from_blog_id, $to_blog_id): void {

		$from_blog_id = (int) $from_blog_id;
		$to_blog_id   = (int) $to_blog_id;

		// The clone may have been deleted while its copy was queued.
		if ($from_blog_id < 1 || $to_blog_id < 1 || $from_blog_id === $to_blog_id || ! get_site($to_blog_id)) {
			return;
		}

		// Resolved in the scheduler's context, like the synchronous copy; a throwing registry is retried below.
		try {
			$adapters        = $this->get_adapters($from_blog_id, $to_blog_id);
			$adapter_failure = empty($adapters) ? 'media_offload_no_adapter: No media-offload adapter is available.' : '';
		} catch (\Throwable $exception) {
			$adapters        = [];
			$adapter_failure = 'media_offload_adapter_exception: ' . $exception->getMessage();
		}

		switch_to_blog($to_blog_id);

		try {
			$status = self::get_status();

			// No record (or a finished one): a stale or duplicate action.
			if (empty($status) || ! in_array($status['state'] ?? '', ['pending', 'running'], true)) {
				return;
			}

			$status['state']      = 'running';
			$status['started_at'] = (int) ($status['started_at'] ?? 0) ?: time();
			$status['passes']     = (int) ($status['passes'] ?? 0) + 1;
			$status['failures']   = (array) ($status['failures'] ?? []);

			self::save_status($status);

			// The host's storage may be unavailable for now: retried like a failed attachment.
			if ('' !== $adapter_failure) {
				$status['failures'][0] = $adapter_failure;

				$this->finish_async_round($status, $from_blog_id, $to_blog_id);

				return;
			}

			try {
				$summary = $this->process_attachments($adapters, $from_blog_id, $to_blog_id, (int) ($status['cursor'] ?? 0), microtime(true) + $this->get_async_time_budget());

				$status['copied']   = (int) ($status['copied'] ?? 0) + $summary['copied'];
				$status['failures'] = $status['failures'] + $summary['failures'];

				if ( ! $summary['complete']) {
					$status['cursor'] = $summary['last_id'];

					self::save_status($status);

					if ($this->queue_async_pass($from_blog_id, $to_blog_id, 0) < 1) {
						$this->fail_unscheduled($status, $from_blog_id, $to_blog_id);
					}

					return;
				}

				// Every attachment was examined: only now is the kept-URL list complete.
				$rewrite_failures = $this->apply_pending_rewrites($this->get_kept_urls($to_blog_id), $to_blog_id);

				if ( ! empty($rewrite_failures)) {
					$status['failures'][0] = sprintf('%d copied media URL prefixes could not be rewritten and remain pending.', count($rewrite_failures));
				}
			} catch (\Throwable $exception) {
				$status['failures'][0] = 'media_offload_pass_failed: ' . $exception->getMessage();
			}

			$this->finish_async_round($status, $from_blog_id, $to_blog_id);
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Close a complete pass: mark the copy done, retry it later, or give up.
	 *
	 * @since n.e.x.t
	 * @param array $status       Current status (destination blog is current).
	 * @param int   $from_blog_id Template blog ID.
	 * @param int   $to_blog_id   Destination blog ID.
	 * @return void
	 */
	protected function finish_async_round(array $status, int $from_blog_id, int $to_blog_id): void {

		$failures = (array) $status['failures'];

		$status['cursor']   = 0;
		$status['failures'] = [];
		$status['failed']   = count($failures);

		if (empty($failures)) {
			$status['state']       = 'done';
			$status['finished_at'] = time();
			$status['elapsed']     = $status['finished_at'] - (int) $status['queued_at'];

			self::save_status($status);

			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copied the offloaded media of template %d in the background: %d attachments in %d s (%d passes).', $to_blog_id, $from_blog_id, (int) $status['copied'], $status['elapsed'], (int) $status['passes'])
			);

			return;
		}

		$status['attempts'] = (int) ($status['attempts'] ?? 0) + 1;

		/**
		 * Filters how many complete passes a background media copy gets before failed attachments are given up.
		 *
		 * @since n.e.x.t
		 * @param int $attempts Maximum attempts.
		 */
		$max_attempts = max(1, (int) apply_filters('wu_duplicate_media_async_max_attempts', 3));

		if ($status['attempts'] < $max_attempts) {
			$status['state'] = 'pending';

			self::save_status($status);

			// Back off: 1, 2, 4 ... minutes.
			if ($this->queue_async_pass($from_blog_id, $to_blog_id, MINUTE_IN_SECONDS * (2 ** ($status['attempts'] - 1))) < 1) {
				$status['failures'] = array_slice($failures, 0, 50, true);

				$this->fail_unscheduled($status, $from_blog_id, $to_blog_id);
			}

			return;
		}

		$status['state']       = 'failed';
		$status['finished_at'] = time();
		$status['elapsed']     = $status['finished_at'] - (int) $status['queued_at'];
		$status['failures']    = array_slice($failures, 0, 50, true);

		self::save_status($status);

		foreach ($failures as $attachment_id => $reason) {
			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copying offloaded media of template %d failed for attachment %d after %d attempts: %s', $to_blog_id, $from_blog_id, $attachment_id, $status['attempts'], $reason),
				LogLevel::WARNING
			);
		}
	}

	/**
	 * Seconds one background pass may spend copying.
	 *
	 * @since n.e.x.t
	 * @return int
	 */
	protected function get_async_time_budget(): int {

		/**
		 * Filters the seconds one background media-copy pass may spend copying.
		 *
		 * Checked after each chunk of attachments, so a pass can run somewhat
		 * longer; 0 copies one chunk per pass.
		 *
		 * @since n.e.x.t
		 * @param int $seconds Time budget.
		 */
		return max(0, (int) apply_filters('wu_duplicate_media_async_time_budget', 50));
	}

	/**
	 * Get the background-copy status of the current blog.
	 *
	 * @since n.e.x.t
	 * @return array Empty when the current blog has no background copy (an inherited record is ignored).
	 */
	public static function get_status(): array {

		$status = get_option(self::STATUS_OPTION, []);

		if ( ! is_array($status) || (int) ($status['blog'] ?? 0) !== get_current_blog_id()) {
			return [];
		}

		return $status;
	}

	/**
	 * Store the background-copy status of the current blog.
	 *
	 * @since n.e.x.t
	 * @param array $status Status values.
	 * @return void
	 */
	protected static function save_status(array $status): void {

		$status['blog'] = get_current_blog_id();

		update_option(self::STATUS_OPTION, $status, false);
	}

	/**
	 * URLs of every attachment of the current blog not copied for it yet (failed or unclaimed).
	 *
	 * The full-pass equivalent of process_attachments()'s kept_urls, for a
	 * copy that ran in several passes.
	 *
	 * @since n.e.x.t
	 * @param int $to_blog_id Destination blog ID (the current blog).
	 * @return string[] Scheme-less URLs.
	 */
	protected function get_kept_urls(int $to_blog_id): array {

		$kept_urls = [];
		$last_id   = 0;

		do {
			$attachment_ids = $this->get_attachment_ids_after($last_id);

			foreach ($attachment_ids as $attachment_id) {
				$last_id = $attachment_id;

				if ((int) get_post_meta($attachment_id, self::COPIED_META, true) === $to_blog_id) {
					continue;
				}

				foreach ($this->get_attachment_kept_urls($attachment_id, $to_blog_id) as $url) {
					$kept_urls[] = $url;
				}
			}

			$fetched = count($attachment_ids);
		} while ($fetched >= self::BATCH_SIZE);

		return $kept_urls;
	}

	/**
	 * One page of the current blog's attachment IDs (keyset pagination).
	 *
	 * Keyset pagination keeps memory flat and is unaffected by meta writes.
	 *
	 * @since n.e.x.t
	 * @param int $after_id Return IDs greater than this.
	 * @return int[]
	 * @throws \RuntimeException When the query fails: an empty page must mean the end of the attachments.
	 */
	protected function get_attachment_ids_after(int $after_id): array {

		global $wpdb;

		$attachment_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$after_id,
				self::BATCH_SIZE
			)
		);

		if ('' !== $wpdb->last_error) {
			throw new \RuntimeException('The attachment list could not be read.');
		}

		return array_map('intval', $attachment_ids);
	}

	/**
	 * URLs a kept attachment's references may use: its current one and, if an
	 * adapter moved it before failing, the one recorded before the move.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID.
	 * @param int $to_blog_id    Destination blog ID (the current blog).
	 * @return string[] Scheme-less URLs.
	 */
	protected function get_attachment_kept_urls(int $attachment_id, int $to_blog_id): array {

		$kept_urls = [];

		foreach ([(string) wp_get_attachment_url($attachment_id), $this->get_recorded_source_url($attachment_id, $to_blog_id)] as $url) {
			$url = self::strip_scheme($url);

			if ('' !== $url) {
				$kept_urls[] = $url;
			}
		}

		return $kept_urls;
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
	 * Attachments are handed to the adapters in chunks, so an adapter with a
	 * copy_attachments() method can copy the objects of many attachments
	 * concurrently.
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters     Usable adapters.
	 * @param int      $from_blog_id Template blog ID.
	 * @param int      $to_blog_id   Destination blog ID.
	 * @param int      $after_id     Start after this attachment ID (resume point of a partial pass).
	 * @param float    $deadline     Stop after the chunk that passes this microtime; 0 runs to the end.
	 * @return array{failures: array<int,string>, kept_urls: string[], copied: int, last_id: int, complete: bool}
	 *         kept_urls: scheme-less URLs of attachments that failed or that no
	 *         adapter claimed, which must keep resolving after the rewrite.
	 *         complete: whether every attachment after $after_id was examined.
	 */
	protected function process_attachments(array $adapters, int $from_blog_id, int $to_blog_id, int $after_id = 0, float $deadline = 0.0): array {

		$summary = [
			'failures'  => [],
			'kept_urls' => [],
			'copied'    => 0,
			'last_id'   => $after_id,
			'complete'  => true,
		];

		/**
		 * Filters how many attachments are handed to an adapter's copy_attachments() at once.
		 *
		 * @since n.e.x.t
		 * @param int $size Attachments per chunk (1 to 200).
		 */
		$chunk_size = min(self::BATCH_SIZE, max(1, (int) apply_filters('wu_duplicate_media_copy_chunk_size', self::COPY_CHUNK_SIZE)));

		do {
			$attachment_ids = $this->get_attachment_ids_after($summary['last_id']);
			$fetched        = count($attachment_ids);
			$chunk          = [];

			foreach ($attachment_ids as $index => $attachment_id) {
				if ((int) get_post_meta($attachment_id, self::COPIED_META, true) !== $to_blog_id) {
					$chunk[] = $attachment_id;
				}

				$is_last = $index === $fetched - 1;

				if (count($chunk) < $chunk_size && ! $is_last) {
					continue;
				}

				$this->process_chunk($adapters, $from_blog_id, $to_blog_id, $chunk, $summary);

				$chunk              = [];
				$summary['last_id'] = $attachment_id;

				// Out of time, unless this was the very last attachment anyway.
				if ($deadline > 0 && microtime(true) >= $deadline && ! ($is_last && $fetched < self::BATCH_SIZE)) {
					$summary['complete'] = false;

					return $summary;
				}
			}
		} while ($fetched >= self::BATCH_SIZE);

		return $summary;
	}

	/**
	 * Copy a chunk of attachments and add the outcome to the summary.
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters       Usable adapters.
	 * @param int      $from_blog_id   Template blog ID.
	 * @param int      $to_blog_id     Destination blog ID.
	 * @param int[]    $attachment_ids Attachments not yet copied for the destination.
	 * @param array    $summary        Summary of process_attachments(), updated in place.
	 * @return void
	 */
	protected function process_chunk(array $adapters, int $from_blog_id, int $to_blog_id, array $attachment_ids, array &$summary): void {

		if (empty($attachment_ids)) {
			return;
		}

		$results = $this->copy_attachments($adapters, $from_blog_id, $to_blog_id, $attachment_ids);

		foreach ($attachment_ids as $attachment_id) {
			$result = $results[ $attachment_id ] ?? null;

			/*
			 * Moved by an earlier run that stopped before marking it as copied.
			 * Checked only when no adapter claims it: a moved attachment is
			 * usually no longer claimed, while an adapter that still claims one
			 * keeps its own retry state and runs again.
			 */
			if (true === $result || (null === $result && $this->recover_moved_attachment($attachment_id, $to_blog_id))) {
				++$summary['copied'];

				continue;
			}

			if (is_wp_error($result)) {
				$summary['failures'][ $attachment_id ] = $result->get_error_code() . ': ' . $result->get_error_message();
			}

			/*
			 * Failed or unclaimed: its references must keep resolving. Keep its
			 * current URL and, if the adapter moved it before failing, the URL
			 * its references still use (recovered by the next run).
			 */
			foreach ($this->get_attachment_kept_urls($attachment_id, $to_blog_id) as $url) {
				$summary['kept_urls'][] = $url;
			}
		}
	}

	/**
	 * Let the first adapter that claims each attachment copy it.
	 *
	 * Attachments claimed by an adapter with a copy_attachments() method are
	 * copied in one call per adapter; the others one at a time through copy().
	 *
	 * @since n.e.x.t
	 * @param object[] $adapters       Usable adapters.
	 * @param int      $from_blog_id   Template blog ID.
	 * @param int      $to_blog_id     Destination blog ID.
	 * @param int[]    $attachment_ids Attachment IDs (identical in the template and the clone).
	 * @return array<int, true|\WP_Error|null> Per attachment: true once copied, an error, or null when no adapter claims it.
	 */
	protected function copy_attachments(array $adapters, int $from_blog_id, int $to_blog_id, array $attachment_ids): array {

		$results    = [];
		$urls       = [];
		$by_adapter = [];

		foreach ($attachment_ids as $attachment_id) {
			try {
				$adapter = $this->find_adapter($adapters, $attachment_id);

				if (null === $adapter) {
					$results[ $attachment_id ] = null;

					continue;
				}

				$urls[ $attachment_id ] = $this->record_source_url($adapter, $attachment_id, $to_blog_id);

				$by_adapter[ spl_object_id($adapter) ]['adapter'] = $adapter;
				$by_adapter[ spl_object_id($adapter) ]['ids'][]   = $attachment_id;
			} catch (\Throwable $exception) {
				$results[ $attachment_id ] = new \WP_Error('media_offload_adapter_exception', $exception->getMessage());
			}
		}

		foreach ($by_adapter as $group) {
			$adapter = $group['adapter'];

			if (method_exists($adapter, 'copy_attachments')) {
				try {
					$copied = $adapter->copy_attachments($from_blog_id, $to_blog_id, $group['ids']);
				} catch (\Throwable $exception) {
					$copied = array_fill_keys($group['ids'], new \WP_Error('media_offload_adapter_exception', $exception->getMessage()));
				}

				foreach ($group['ids'] as $attachment_id) {
					$results[ $attachment_id ] = is_array($copied) && array_key_exists($attachment_id, $copied) ? $copied[ $attachment_id ] : false;
				}

				continue;
			}

			foreach ($group['ids'] as $attachment_id) {
				try {
					$results[ $attachment_id ] = $adapter->copy($from_blog_id, $to_blog_id, $attachment_id, $attachment_id);
				} catch (\Throwable $exception) {
					$results[ $attachment_id ] = new \WP_Error('media_offload_adapter_exception', $exception->getMessage());
				}
			}
		}

		foreach ($urls as $attachment_id => $url_before) {
			$results[ $attachment_id ] = $this->finish_attachment($attachment_id, $to_blog_id, $url_before, $results[ $attachment_id ]);
		}

		return $results;
	}

	/**
	 * Record the URL the clone's references use before an adapter copies the attachment.
	 *
	 * @since n.e.x.t
	 * @param object $adapter       Adapter that claims the attachment.
	 * @param int    $attachment_id Attachment ID.
	 * @param int    $to_blog_id    Destination blog ID (the current blog).
	 * @return string The URL before the copy.
	 */
	protected function record_source_url($adapter, int $attachment_id, int $to_blog_id): string {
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

		return $url_before;
	}

	/**
	 * Mark an attachment the adapter copied, after storing its moved URL prefix.
	 *
	 * @since n.e.x.t
	 * @param int                  $attachment_id Attachment ID.
	 * @param int                  $to_blog_id    Destination blog ID (the current blog).
	 * @param string               $url_before    URL recorded before the copy.
	 * @param true|\WP_Error|mixed $result       Adapter result.
	 * @return true|\WP_Error
	 */
	protected function finish_attachment(int $attachment_id, int $to_blog_id, string $url_before, $result) {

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
	 * @return array<string,string> Prefixes whose database rewrite failed.
	 */
	protected function apply_pending_rewrites(array $kept_urls, int $to_blog_id): array {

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
			return [];
		}

		$failed    = $this->rewrite_urls($ready, $to_blog_id);
		$rewritten = array_diff_key($ready, $failed);

		// Forget only successful rewrites; deferred and failed prefixes stay pending.
		self::save_pending_rewrites(array_diff_key(self::get_pending_rewrites(), $rewritten));

		return $failed;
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
	 * @return array<string,string> Prefixes whose database rewrite failed.
	 */
	protected function rewrite_urls(array $url_map, int $to_blog_id): array {

		global $wpdb;

		// Defines MUCD_Data and MUCD_Option; a no-op when already loaded.
		require_once WP_ULTIMO_PLUGIN_DIR . '/inc/duplication/duplicate.php';

		$prefix = $wpdb->get_blog_prefix($to_blog_id);
		$failed = [];

		foreach ($url_map as $from => $to) {
			$succeeded    = true;
			$replacements = [
				$from                          => $to,
				str_replace('/', '\\/', $from) => str_replace('/', '\\/', $to),
			];

			foreach (\MUCD_Option::get_fields_to_update() as $table => $fields) {
				foreach ($replacements as $from_string => $to_string) {
					$succeeded = \MUCD_Data::update_as_warning_result($prefix . $table, $fields, $from_string, $to_string, (string) $table) && $succeeded;
				}
			}

			if ( ! $succeeded) {
				$failed[ $from ] = $to;
			}
		}

		$this->invalidate_rewritten_caches(array_values($url_map));

		return $failed;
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
