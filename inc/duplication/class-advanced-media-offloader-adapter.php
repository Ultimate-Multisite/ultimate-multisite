<?php
/**
 * Media-offload adapter for the Advanced Media Offloader plugin.
 *
 * @package WP_Ultimo
 * @subpackage Duplication
 * @since n.e.x.t
 */

namespace WP_Ultimo\Duplication;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Copies the remote objects of an Advanced Media Offloader attachment to the
 * destination site's location and points the clone's `advmo_path` at it.
 *
 * Opt-in: nothing registers this adapter. A host adds it through the
 * `wu_duplicate_media_adapters` filter, together with the storage operation
 * that only the host's provider can perform (server-side copy):
 *
 *     add_filter('wu_duplicate_media_adapters', function ($adapters) {
 *         $adapters[] = new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter();
 *         return $adapters;
 *     });
 *     add_filter('wu_duplicate_media_copy_object', function ($result, $source_key, $destination_key, $context) {
 *         return my_provider_copy($context['bucket'], $source_key, $destination_key); // true|WP_Error.
 *     }, 10, 4);
 *
 * A host that can copy several objects at once (concurrently) registers
 * `wu_duplicate_media_copy_objects` instead; it receives every object pair of
 * a batch of attachments in one call. The per-object filter stays the fallback.
 *
 * Without a handler on either filter the adapter returns an error and leaves
 * the attachment untouched. It only reads from the source keys: it never
 * deletes or modifies them.
 *
 * The copy happens remotely and needs no local files, so a host using this
 * adapter can turn off template file copying: the clone's uploads folder
 * stays empty and the content URLs still move to the clone's own prefix.
 *
 * Meta used (written by Advanced Media Offloader): `advmo_offloaded`,
 * `advmo_path` (the object directory of the attachment) and `advmo_bucket`.
 *
 * @since n.e.x.t
 */
class Advanced_Media_Offloader_Adapter implements Media_Offload_Adapter {

	/**
	 * Claims attachments Advanced Media Offloader offloaded, whose path is set.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID in the destination site.
	 * @return bool
	 */
	public function supports(int $attachment_id) {

		$path = trim((string) get_post_meta($attachment_id, 'advmo_path', true), '/');

		return (bool) get_post_meta($attachment_id, 'advmo_offloaded', true)
			&& '' !== $path
			&& ! $this->is_in_site_location($path, get_current_blog_id());
	}

	/**
	 * Repair a missing trailing slash on the object directory the clone inherited.
	 *
	 * Templates made while the adapter dropped the slash keep a path such as
	 * `sites/12/2026/12`, so their URLs read `.../2026/12file.webp`. Fixing it first
	 * gives the copier a well formed URL to work out the moved prefix from.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID in the destination site.
	 * @return void
	 */
	public function prepare(int $attachment_id) {

		$path = (string) get_post_meta($attachment_id, 'advmo_path', true);

		if ('' !== trim($path, '/') && ! str_ends_with($path, '/') && get_post_meta($attachment_id, 'advmo_offloaded', true)) {
			update_post_meta($attachment_id, 'advmo_path', trailingslashit($path));
		}
	}

	/**
	 * Copy every object of the attachment, then repoint `advmo_path`.
	 *
	 * The meta is rewritten only once every object was copied, so a failure
	 * leaves the clone exactly as it was and a later run retries it.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog         Template blog ID.
	 * @param int $to_blog           Destination blog ID (the current blog).
	 * @param int $source_attachment Attachment ID in the template site.
	 * @param int $new_attachment    Attachment ID in the destination site.
	 * @return true|\WP_Error
	 */
	public function copy(int $from_blog, int $to_blog, int $source_attachment, int $new_attachment) {

		unset($source_attachment);

		$results = $this->copy_attachments($from_blog, $to_blog, [$new_attachment]);

		return $results[ $new_attachment ] ?? new \WP_Error('media_offload_copy_object_failed', __('An offloaded object could not be copied.', 'ultimate-multisite'));
	}

	/**
	 * Copy the objects of several attachments together, then repoint each `advmo_path`.
	 *
	 * The object pairs of all the attachments go to `wu_duplicate_media_copy_objects`
	 * in one call (per bucket), so a host can copy them concurrently. Without a
	 * bulk handler each object goes through `wu_duplicate_media_copy_object`.
	 *
	 * An attachment's meta is rewritten only once every one of its objects was
	 * copied; a failed object fails only the attachment it belongs to.
	 *
	 * @since n.e.x.t
	 * @param int   $from_blog      Template blog ID.
	 * @param int   $to_blog        Destination blog ID (the current blog).
	 * @param int[] $attachment_ids Attachment IDs in the destination site (identical in the template).
	 * @return array<int, true|\WP_Error> Result per attachment ID.
	 */
	public function copy_attachments(int $from_blog, int $to_blog, array $attachment_ids): array {

		$results = [];
		$plans   = [];
		$groups  = [];

		foreach ($attachment_ids as $attachment_id) {
			$attachment_id = (int) $attachment_id;
			$plan          = $this->plan_copy($from_blog, $to_blog, $attachment_id);

			if ( ! is_array($plan)) {
				$results[ $attachment_id ] = $plan;

				continue;
			}

			$plans[ $attachment_id ] = $plan;

			foreach ($plan['pairs'] as $source_key => $destination_key) {
				$groups[ $plan['bucket'] ]['pairs'][ $source_key ]    = $destination_key;
				$groups[ $plan['bucket'] ]['owners'][ $source_key ][] = $attachment_id;
			}
		}

		$copied = [];

		foreach ($groups as $bucket => $group) {
			$copied[ $bucket ] = $this->copy_objects((string) $bucket, $group['pairs'], $group['owners'], $from_blog, $to_blog);
		}

		foreach ($plans as $attachment_id => $plan) {
			$results[ $attachment_id ] = true;

			foreach (array_keys($plan['pairs']) as $source_key) {
				$result = $copied[ $plan['bucket'] ][ $source_key ] ?? null;

				if (true !== $result) {
					$results[ $attachment_id ] = is_wp_error($result) ? $result : new \WP_Error('media_offload_copy_object_failed', __('An offloaded object could not be copied.', 'ultimate-multisite'));

					continue 2;
				}
			}

			/*
			 * Advanced Media Offloader stores the object directory with a trailing
			 * slash and builds every URL as advmo_path . file name. Without it the
			 * copy's URLs lose the slash before the file name and every image 404s.
			 */
			update_post_meta($attachment_id, 'advmo_path', trailingslashit($plan['destination_path']));
		}

		return $results;
	}

	/**
	 * Work out the objects one attachment needs copied and where they go.
	 *
	 * @since n.e.x.t
	 * @param int $from_blog      Template blog ID.
	 * @param int $to_blog        Destination blog ID.
	 * @param int $new_attachment Attachment ID in the destination site.
	 * @return true|\WP_Error|array{bucket: string, destination_path: string, pairs: array<string,string>}
	 *         True when nothing needs copying, an error, or the source key => destination key pairs.
	 */
	protected function plan_copy(int $from_blog, int $to_blog, int $new_attachment) {

		$source_path = trim((string) get_post_meta($new_attachment, 'advmo_path', true), '/');

		// Already under the destination site's location: nothing to copy.
		if ($this->is_in_site_location($source_path, $to_blog)) {
			return true;
		}

		/**
		 * Filters the object directory the duplicated attachment is copied to.
		 *
		 * The default swaps the `sites/<id>/` path segment for `sites/<new site id>/`.
		 * Return the unchanged source path to refuse the copy.
		 *
		 * @since n.e.x.t
		 * @param string $destination_path Destination object directory, no surrounding slashes.
		 * @param string $source_path      Source object directory, no surrounding slashes.
		 * @param int    $from_blog        Template blog ID.
		 * @param int    $to_blog          Destination blog ID.
		 * @param int    $new_attachment   Attachment ID in the destination site.
		 */
		$destination_path = trim((string) apply_filters('wu_duplicate_media_destination_path', $this->get_default_destination_path($source_path, $from_blog, $to_blog), $source_path, $from_blog, $to_blog, $new_attachment), '/');

		if ($destination_path === $source_path) {
			return new \WP_Error('media_offload_no_destination', __('The attachment already has, or cannot be given, its own storage location.', 'ultimate-multisite'));
		}

		$files = $this->get_object_files($new_attachment);

		// Nothing would be copied, so repointing the meta would break the attachment.
		if (empty($files)) {
			return new \WP_Error('media_offload_no_objects', __('The attachment has no file metadata, so its offloaded objects cannot be listed.', 'ultimate-multisite'));
		}

		$pairs = [];

		foreach ($files as $file) {
			$pairs[ $source_path . '/' . $file ] = $destination_path . '/' . $file;
		}

		return [
			'bucket'           => (string) get_post_meta($new_attachment, 'advmo_bucket', true),
			'destination_path' => $destination_path,
			'pairs'            => $pairs,
		];
	}

	/**
	 * Copy object pairs of one bucket: through the bulk handler, or one at a time.
	 *
	 * @since n.e.x.t
	 * @param string                 $bucket    Bucket the objects live in.
	 * @param array<string,string>   $pairs     Source key => destination key.
	 * @param array<string,int[]>    $owners    Source key => attachment IDs it belongs to.
	 * @param int                    $from_blog Template blog ID.
	 * @param int                    $to_blog   Destination blog ID.
	 * @return array<string, true|\WP_Error> Result per source key.
	 */
	protected function copy_objects(string $bucket, array $pairs, array $owners, int $from_blog, int $to_blog): array {

		$attachment_ids = array_values(array_unique(array_merge(...array_values($owners))));

		/**
		 * Copies many remote objects, server side, from the template's location to the new site's.
		 *
		 * Lets a host copy the objects concurrently. Must only read the source
		 * keys. Return true when every object was copied, a WP_Error when none
		 * was, an array of source key => true|WP_Error for per-object results
		 * (a missing key counts as failed), or null when no bulk handler is
		 * registered: each object then goes through `wu_duplicate_media_copy_object`.
		 * Never put secrets (keys, tokens) in an error.
		 *
		 * @since n.e.x.t
		 * @param true|\WP_Error|array|null $result  Copy result.
		 * @param array<string,string>      $pairs   Source key => destination key.
		 * @param array                     $context bucket, from_blog, to_blog and attachment_ids.
		 */
		$result = apply_filters(
			'wu_duplicate_media_copy_objects',
			null,
			$pairs,
			[
				'bucket'         => $bucket,
				'from_blog'      => $from_blog,
				'to_blog'        => $to_blog,
				'attachment_ids' => $attachment_ids,
			]
		);

		if (null === $result) {
			return $this->copy_objects_one_by_one($bucket, $pairs, $owners, $from_blog, $to_blog);
		}

		$results = [];

		foreach (array_keys($pairs) as $source_key) {
			if (true === $result || is_wp_error($result)) {
				$results[ $source_key ] = $result;
			} elseif (is_array($result) && (true === ($result[ $source_key ] ?? null) || is_wp_error($result[ $source_key ] ?? null))) {
				$results[ $source_key ] = $result[ $source_key ];
			} else {
				$results[ $source_key ] = new \WP_Error('media_offload_copy_object_failed', __('An offloaded object could not be copied.', 'ultimate-multisite'));
			}
		}

		return $results;
	}

	/**
	 * Copy object pairs through the per-object filter, skipping the rest of a failed attachment.
	 *
	 * @since n.e.x.t
	 * @param string               $bucket    Bucket the objects live in.
	 * @param array<string,string> $pairs     Source key => destination key.
	 * @param array<string,int[]>  $owners    Source key => attachment IDs it belongs to.
	 * @param int                  $from_blog Template blog ID.
	 * @param int                  $to_blog   Destination blog ID.
	 * @return array<string, true|\WP_Error> Result per source key; skipped keys are absent.
	 */
	protected function copy_objects_one_by_one(string $bucket, array $pairs, array $owners, int $from_blog, int $to_blog): array {

		$results = [];
		$failed  = [];

		foreach ($pairs as $source_key => $destination_key) {
			$attachment_ids = $owners[ $source_key ] ?? [];

			// The attachments of this object already failed: copying it changes nothing.
			if ( ! empty($attachment_ids) && empty(array_diff($attachment_ids, array_keys($failed)))) {
				continue;
			}

			/**
			 * Copies one remote object, server side, from the template's location to the new site's.
			 *
			 * Must only read the source key. Return true on success or a WP_Error;
			 * null means no handler is registered. Never put secrets (keys, tokens) in the error.
			 *
			 * @since n.e.x.t
			 * @param true|\WP_Error|null $result          Copy result.
			 * @param string              $source_key      Source object key.
			 * @param string              $destination_key Destination object key.
			 * @param array               $context         bucket, from_blog, to_blog and attachment_id.
			 */
			$result = apply_filters(
				'wu_duplicate_media_copy_object',
				null,
				$source_key,
				$destination_key,
				[
					'bucket'        => $bucket,
					'from_blog'     => $from_blog,
					'to_blog'       => $to_blog,
					'attachment_id' => (int) ($attachment_ids[0] ?? 0),
				]
			);

			if (null === $result) {
				$result = new \WP_Error('media_offload_no_copy_handler', __('No handler is registered to copy offloaded objects.', 'ultimate-multisite'));
			} elseif (true !== $result && ! is_wp_error($result)) {
				$result = new \WP_Error('media_offload_copy_object_failed', __('An offloaded object could not be copied.', 'ultimate-multisite'));
			}

			$results[ $source_key ] = $result;

			if (true !== $result) {
				$failed += array_fill_keys($attachment_ids, true);
			}
		}

		return $results;
	}

	/**
	 * Default destination: swap the `sites/<id>/` path segment for `sites/<to>/`.
	 *
	 * Any site ID is swapped, not only the template's, so a template whose own
	 * media came from another site still gets a location of its own.
	 *
	 * @since n.e.x.t
	 * @param string $source_path Source object directory.
	 * @param int    $from_blog   Template blog ID.
	 * @param int    $to_blog     Destination blog ID.
	 * @return string The source path unchanged when it has no `sites/<id>` segment.
	 */
	protected function get_default_destination_path(string $source_path, int $from_blog, int $to_blog): string {

		return (string) preg_replace('#(^|/)sites/\d+(?=/|$)#', '${1}sites/' . $to_blog, $source_path, 1);
	}

	/**
	 * Whether an object directory sits under a site's `sites/<id>/` segment.
	 *
	 * @since n.e.x.t
	 * @param string $path    Object directory.
	 * @param int    $blog_id Blog ID.
	 * @return bool
	 */
	protected function is_in_site_location(string $path, int $blog_id): bool {

		return 1 === preg_match('#(^|/)sites/' . $blog_id . '(/|$)#', $path);
	}

	/**
	 * List the file names of every object of the attachment: original, scaled and all sizes.
	 *
	 * @since n.e.x.t
	 * @param int $attachment_id Attachment ID.
	 * @return string[] File names relative to the attachment's object directory.
	 */
	protected function get_object_files(int $attachment_id): array {

		$files    = [];
		$main     = (string) get_post_meta($attachment_id, '_wp_attached_file', true);
		$metadata = wp_get_attachment_metadata($attachment_id);

		if ('' !== $main) {
			$files[] = wp_basename($main);
		}

		if (is_array($metadata)) {
			if ( ! empty($metadata['original_image'])) {
				$files[] = wp_basename((string) $metadata['original_image']);
			}

			foreach ((array) ($metadata['sizes'] ?? []) as $size) {
				if ( ! empty($size['file'])) {
					$files[] = wp_basename((string) $size['file']);
				}
			}
		}

		return array_values(array_unique($files));
	}
}
