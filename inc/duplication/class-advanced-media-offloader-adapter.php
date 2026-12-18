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

		return $results[ $new_attachment ] ?? self::copy_failed_error();
	}

	/**
	 * Copy the objects of several attachments together, then repoint each `advmo_path`.
	 *
	 * The object pairs of all the attachments go to `wu_duplicate_media_copy_objects`
	 * in as few calls as possible (one per bucket, unless a source object must go
	 * to two destinations), so a host can copy them concurrently. Without a bulk
	 * handler each attachment's objects go through `wu_duplicate_media_copy_object`.
	 *
	 * An attachment's meta is rewritten only once every one of its objects was
	 * copied; a failed object fails only the attachments it belongs to.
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

		foreach ($attachment_ids as $attachment_id) {
			$attachment_id = (int) $attachment_id;
			$plan          = $this->plan_copy($from_blog, $to_blog, $attachment_id);

			if (is_array($plan)) {
				$plans[ $attachment_id ] = $plan;
			} else {
				$results[ $attachment_id ] = $plan;
			}
		}

		$copied = $this->copy_planned_objects($plans, $from_blog, $to_blog);

		foreach ($plans as $attachment_id => $plan) {
			if (null === $copied) {
				// No bulk handler: copy this attachment's objects one by one, with its own context.
				$result = $this->copy_plan_one_by_one($plan, $attachment_id, $from_blog, $to_blog);
			} else {
				$result = true;

				foreach ($plan['pairs'] as $source_key => $destination_key) {
					$object = $copied[ $plan['bucket'] ][ $source_key . "\0" . $destination_key ] ?? null;

					if (true !== $object) {
						$result = is_wp_error($object) ? $object : self::copy_failed_error();

						break;
					}
				}
			}

			if (true === $result) {
				/*
				 * Advanced Media Offloader stores the object directory with a trailing
				 * slash and builds every URL as advmo_path . file name. Without it the
				 * copy's URLs lose the slash before the file name and every image 404s.
				 */
				update_post_meta($attachment_id, 'advmo_path', trailingslashit($plan['destination_path']));
			}

			$results[ $attachment_id ] = $result;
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
	 * Copy the planned objects through the bulk handler.
	 *
	 * Pairs are grouped per bucket into calls in which every source key has one
	 * destination; identical pairs of different attachments are sent once.
	 *
	 * @since n.e.x.t
	 * @param array $plans     Attachment ID => plan from plan_copy().
	 * @param int   $from_blog Template blog ID.
	 * @param int   $to_blog   Destination blog ID.
	 * @return array<string, array<string, true|\WP_Error>>|null Bucket => "source\0destination" => result,
	 *         or null when no bulk handler is registered.
	 */
	protected function copy_planned_objects(array $plans, int $from_blog, int $to_blog): ?array {

		$calls = [];

		foreach ($plans as $attachment_id => $plan) {
			foreach ($plan['pairs'] as $source_key => $destination_key) {
				$index = 0;

				// The first call that does not send this source elsewhere.
				while (isset($calls[ $plan['bucket'] ][ $index ]['pairs'][ $source_key ]) && $calls[ $plan['bucket'] ][ $index ]['pairs'][ $source_key ] !== $destination_key) {
					++$index;
				}

				$calls[ $plan['bucket'] ][ $index ]['pairs'][ $source_key ]        = $destination_key;
				$calls[ $plan['bucket'] ][ $index ]['ids'][ (int) $attachment_id ] = true;
			}
		}

		$copied = [];

		foreach ($calls as $bucket => $bucket_calls) {
			foreach ($bucket_calls as $call) {
				$context = [
					'bucket'         => (string) $bucket,
					'from_blog'      => $from_blog,
					'to_blog'        => $to_blog,
					'attachment_ids' => array_keys($call['ids']),
				];

				try {
					/**
					 * Copies many remote objects, server side, from the template's location to the new site's.
					 *
					 * Lets a host copy the objects concurrently. Must only read the source
					 * keys. Return true when every object was copied, a WP_Error when none
					 * was, an array of source key => true|WP_Error for per-object results
					 * (a missing key counts as failed), or null when no bulk handler is
					 * registered: each attachment's objects then go through
					 * `wu_duplicate_media_copy_object`. Never put secrets (keys, tokens) in an error.
					 *
					 * @since n.e.x.t
					 * @param true|\WP_Error|array|null $result  Copy result.
					 * @param array<string,string>      $pairs   Source key => destination key.
					 * @param array                     $context bucket, from_blog, to_blog and attachment_ids.
					 */
					$result = apply_filters('wu_duplicate_media_copy_objects', null, $call['pairs'], $context);
				} catch (\Throwable $exception) {
					$result = new \WP_Error('media_offload_copy_handler_exception', $exception->getMessage());
				}

				if (null === $result) {
					return null;
				}

				foreach ($call['pairs'] as $source_key => $destination_key) {
					$object = is_array($result) ? ($result[ $source_key ] ?? null) : $result;

					$copied[ $bucket ][ $source_key . "\0" . $destination_key ] = true === $object || is_wp_error($object) ? $object : self::copy_failed_error();
				}
			}
		}

		return $copied;
	}

	/**
	 * Copy one attachment's objects through the per-object filter, stopping at the first failure.
	 *
	 * @since n.e.x.t
	 * @param array $plan          Plan from plan_copy().
	 * @param int   $attachment_id Attachment ID in the destination site.
	 * @param int   $from_blog     Template blog ID.
	 * @param int   $to_blog       Destination blog ID.
	 * @return true|\WP_Error
	 */
	protected function copy_plan_one_by_one(array $plan, int $attachment_id, int $from_blog, int $to_blog) {

		$context = [
			'bucket'        => $plan['bucket'],
			'from_blog'     => $from_blog,
			'to_blog'       => $to_blog,
			'attachment_id' => $attachment_id,
		];

		foreach ($plan['pairs'] as $source_key => $destination_key) {
			try {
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
				$result = apply_filters('wu_duplicate_media_copy_object', null, (string) $source_key, $destination_key, $context);
			} catch (\Throwable $exception) {
				$result = new \WP_Error('media_offload_copy_handler_exception', $exception->getMessage());
			}

			if (null === $result) {
				return new \WP_Error('media_offload_no_copy_handler', __('No handler is registered to copy offloaded objects.', 'ultimate-multisite'));
			}

			if (true !== $result) {
				return is_wp_error($result) ? $result : self::copy_failed_error();
			}
		}

		return true;
	}

	/**
	 * Error for an object that was not reported as copied.
	 *
	 * @since n.e.x.t
	 * @return \WP_Error
	 */
	protected static function copy_failed_error(): \WP_Error {

		return new \WP_Error('media_offload_copy_object_failed', __('An offloaded object could not be copied.', 'ultimate-multisite'));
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
