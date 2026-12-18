<?php
/**
 * Test case for the media-offload copier used during site duplication.
 *
 * @package WP_Ultimo
 * @subpackage Tests
 */

namespace WP_Ultimo\Tests\Duplication;

use WP_Ultimo\Duplication\Media_Offload_Adapter;
use WP_Ultimo\Duplication\Media_Offload_Copier;
use WP_UnitTestCase;

/**
 * Test the Media_Offload_Copier orchestrator.
 */
class Media_Offload_Copier_Test extends WP_UnitTestCase {

	/**
	 * Template blog ID.
	 *
	 * @var int
	 */
	private $from_blog_id;

	/**
	 * Cloned blog ID.
	 *
	 * @var int
	 */
	private $to_blog_id;

	/**
	 * Cloned attachment ID.
	 *
	 * @var int
	 */
	private $attachment_id;

	/**
	 * Stub adapter: the "remote" objects are entries in an array. Exposes the
	 * public properties $copied (destinations written) and $fail.
	 *
	 * @var Media_Offload_Adapter
	 */
	private $adapter;

	/**
	 * Create a template and a clone whose attachment still points at the template.
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! is_multisite()) {
			$this->markTestSkipped('Media offload tests require multisite');
		}

		$this->from_blog_id = self::factory()->blog->create();
		$this->to_blog_id   = self::factory()->blog->create();
		$this->adapter      = new class() implements Media_Offload_Adapter {

			/**
			 * Remote objects, keyed by object directory.
			 *
			 * @var array
			 */
			public $objects = [];

			/**
			 * Destinations the adapter wrote to.
			 *
			 * @var array
			 */
			public $copied = [];

			/**
			 * Whether copy() fails.
			 *
			 * @var bool
			 */
			public $fail = false;

			/**
			 * Attachment IDs whose copy() fails.
			 *
			 * @var int[]
			 */
			public $fail_ids = [];

			/**
			 * Claim attachments whose stub path is not under the current site.
			 *
			 * @param int $attachment_id Attachment ID.
			 * @return bool
			 */
			public function supports(int $attachment_id) {

				$path = (string) get_post_meta($attachment_id, 'stub_path', true);

				return '' !== $path && false === strpos($path, 'sites/' . get_current_blog_id() . '/');
			}

			/**
			 * Copy the object to the destination directory and repoint the meta.
			 *
			 * @param int $from_blog         Template blog ID.
			 * @param int $to_blog           Destination blog ID.
			 * @param int $source_attachment Source attachment ID.
			 * @param int $new_attachment    New attachment ID.
			 * @return true|\WP_Error
			 * @throws \RuntimeException When stop_after_move is set, after moving the attachment.
			 */
			public function copy(int $from_blog, int $to_blog, int $source_attachment, int $new_attachment) {

				if ($this->fail || in_array($new_attachment, $this->fail_ids, true)) {
					return new \WP_Error('stub_failure', 'Stub failure');
				}

				$source      = (string) get_post_meta($new_attachment, 'stub_path', true);
				$destination = str_replace('sites/' . $from_blog . '/', 'sites/' . $to_blog . '/', $source);

				$this->objects[ $destination ] = $this->objects[ $source ] ?? 'bytes';
				$this->copied[]                = $destination;

				update_post_meta($new_attachment, 'stub_path', $destination);

				if ($this->stop_after_move) {
					throw new \RuntimeException('Stopped after moving the attachment');
				}

				return true;
			}

			/**
			 * Whether copy() throws after it moved the attachment.
			 *
			 * @var bool
			 */
			public $stop_after_move = false;
		};

		switch_to_blog($this->to_blog_id);

		$this->attachment_id = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Placeholder',
			]
		);

		$source_dir = 'cdn.example.com/sites/' . $this->from_blog_id . '/2026/11';

		update_post_meta($this->attachment_id, 'stub_path', $source_dir . '/image.jpg');
		update_option('woocommerce_placeholder_image', $this->attachment_id);
		update_option('theme_mods_test', ['logo' => 'https://cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/image.jpg']);

		restore_current_blog();

		$adapter = $this->adapter;

		add_filter(
			'wu_duplicate_media_adapters',
			function ($adapters) use ($adapter) {
				$adapters[] = $adapter;

				return $adapters;
			}
		);

		// Offload plugins serve the URL from their own meta.
		add_filter(
			'wp_get_attachment_url',
			function ($url, $post_id) {
				$path = (string) get_post_meta($post_id, 'stub_path', true);

				return '' === $path ? $url : 'https://' . $path;
			},
			10,
			2
		);
	}

	/**
	 * Remove the test blogs.
	 */
	public function tearDown(): void {
		wpmu_delete_blog($this->from_blog_id, true);
		wpmu_delete_blog($this->to_blog_id, true);

		parent::tearDown();
	}

	/**
	 * The clone's meta, options and content point at its own location.
	 */
	public function test_copy_media_rewrites_attachment_meta_and_urls() {

		$result = Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id);

		$this->assertTrue($result);

		switch_to_blog($this->to_blog_id);

		$path = get_post_meta($this->attachment_id, 'stub_path', true);

		$this->assertStringContainsString('sites/' . $this->to_blog_id . '/', $path);
		$this->assertStringNotContainsString('sites/' . $this->from_blog_id . '/', $path);
		$this->assertSame($this->attachment_id, (int) get_option('woocommerce_placeholder_image'));
		$this->assertSame(
			['logo' => 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/image.jpg'],
			get_option('theme_mods_test')
		);

		restore_current_blog();

		// The template's object is only read, never moved or removed.
		$this->assertCount(1, $this->adapter->copied);
	}

	/**
	 * Running the step again changes nothing.
	 */
	public function test_copy_media_is_idempotent() {

		$copier = Media_Offload_Copier::get_instance();

		$copier->copy_media($this->from_blog_id, $this->to_blog_id);
		$copier->copy_media($this->from_blog_id, $this->to_blog_id);

		$this->assertCount(1, $this->adapter->copied);
	}

	/**
	 * A failing adapter returns a summary and leaves the attachment as it was.
	 */
	public function test_failing_adapter_is_non_fatal_and_retryable() {

		$this->adapter->fail = true;

		$result = Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id);

		$this->assertWPError($result);
		$this->assertSame('media_offload_copy_failed', $result->get_error_code());
		$this->assertArrayHasKey($this->attachment_id, $result->get_error_data()['failures']);

		// Fixed adapter: the next run picks the attachment up again.
		$this->adapter->fail = false;

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertCount(1, $this->adapter->copied);
	}

	/**
	 * Without a registered adapter the step does nothing.
	 */
	public function test_no_adapter_is_a_no_op() {

		remove_all_filters('wu_duplicate_media_adapters');

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));

		switch_to_blog($this->to_blog_id);

		$this->assertStringContainsString('sites/' . $this->from_blog_id . '/', get_post_meta($this->attachment_id, 'stub_path', true));

		restore_current_blog();
	}

	/**
	 * The moved prefix keeps the trailing slash so site 2 never matches site 25.
	 */
	public function test_get_moved_prefix() {

		$this->assertSame(
			[
				'from' => 'cdn.example.com/sites/2/',
				'to'   => 'cdn.example.com/sites/25/',
			],
			Media_Offload_Copier::get_moved_prefix('https://cdn.example.com/sites/2/2026/11/a.jpg', 'https://cdn.example.com/sites/25/2026/11/a.jpg')
		);
		$this->assertNull(Media_Offload_Copier::get_moved_prefix('https://cdn.example.com/a.jpg', 'https://cdn.example.com/a.jpg'));
	}

	/**
	 * A malformed old URL (no slash before the file name) must not yield a short prefix
	 * that rewrites `sites/<template>/` into `sites/<clone>/<template>/`.
	 */
	public function test_get_moved_prefix_ignores_malformed_source_url() {

		$this->assertNull(
			Media_Offload_Copier::get_moved_prefix('https://cdn.example.com/networks/1/sites/186woocommerce-placeholder.webp', 'https://cdn.example.com/networks/1/sites/190/woocommerce-placeholder.webp')
		);
		$this->assertNull(
			Media_Offload_Copier::get_moved_prefix('https://cdn.example.com/networks/1/sites/186/2026/12a.webp', 'https://cdn.example.com/networks/1/sites/190/2026/12/a.webp')
		);
	}

	/**
	 * The adapter restores a missing trailing slash inherited from the template.
	 */
	public function test_amo_adapter_prepare_restores_trailing_slash() {

		switch_to_blog($this->to_blog_id);

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'No slash',
			]
		);

		update_post_meta($attachment, 'advmo_offloaded', '1');
		update_post_meta($attachment, 'advmo_path', 'networks/1/sites/' . $this->from_blog_id . '/2026/12');

		$adapter = new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter();
		$adapter->prepare($attachment);

		$this->assertSame('networks/1/sites/' . $this->from_blog_id . '/2026/12/', get_post_meta($attachment, 'advmo_path', true));

		restore_current_blog();
	}

	/**
	 * A failed attachment under the same prefix defers the rewrite, so its
	 * references keep pointing at the template's existing object.
	 */
	public function test_failed_attachment_defers_shared_prefix_rewrite() {

		$from_url = 'https://cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/';
		$to_url   = 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/';

		switch_to_blog($this->to_blog_id);

		$second = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Second',
			]
		);

		update_post_meta($second, 'stub_path', 'cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/second.jpg');
		update_option('theme_mods_second', ['logo' => $from_url . 'second.jpg']);

		restore_current_blog();

		$this->adapter->fail_ids = [$second];

		$result = Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id);

		$this->assertWPError($result);

		switch_to_blog($this->to_blog_id);

		$this->assertSame(['logo' => $from_url . 'image.jpg'], get_option('theme_mods_test'));
		$this->assertSame(['logo' => $from_url . 'second.jpg'], get_option('theme_mods_second'));
		$this->assertNotEmpty(Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();

		$this->adapter->fail_ids = [];

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));

		switch_to_blog($this->to_blog_id);

		$this->assertSame(['logo' => $to_url . 'image.jpg'], get_option('theme_mods_test'));
		$this->assertSame(['logo' => $to_url . 'second.jpg'], get_option('theme_mods_second'));
		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();
	}

	/**
	 * A run that stops after copying but before the rewrite leaves the prefix
	 * for the next run, which applies it without copying again.
	 */
	public function test_interrupted_rewrite_is_applied_by_next_run() {

		$interrupt = static function () {
			throw new \RuntimeException('Interrupted before the rewrite');
		};

		add_filter('mucd_default_fields_to_update', $interrupt);

		try {
			Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id);

			$this->fail('The rewrite should have been interrupted.');
		} catch (\RuntimeException $exception) {
			$this->assertSame('Interrupted before the rewrite', $exception->getMessage());
		}

		remove_filter('mucd_default_fields_to_update', $interrupt);

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertCount(1, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);

		$this->assertSame(
			['logo' => 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/image.jpg'],
			get_option('theme_mods_test')
		);
		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();
	}

	/**
	 * A failed database rewrite stays pending and is applied by the next run.
	 */
	public function test_failed_database_rewrite_is_applied_by_next_run() {

		global $wpdb;

		$failed     = false;
		$to_blog_id = $this->to_blog_id;
		$break      = static function ($query) use (&$failed, $wpdb, $to_blog_id) {
			if ( ! $failed && str_starts_with($query, "UPDATE `{$wpdb->options}` SET `option_value`") && str_contains($query, 'sites/' . $to_blog_id . '/')) {
				$failed = true;

				return str_replace($wpdb->options, $wpdb->options . '_missing', $query);
			}

			return $query;
		};

		add_filter('query', $break);

		$result = Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id);

		remove_filter('query', $break);

		$this->assertWPError($result);
		$this->assertSame('media_offload_rewrite_failed', $result->get_error_code());

		switch_to_blog($this->to_blog_id);

		$this->assertNotEmpty(Media_Offload_Copier::get_pending_rewrites());
		$this->assertStringContainsString('sites/' . $this->from_blog_id . '/', get_option('theme_mods_test')['logo']);

		restore_current_blog();

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertCount(1, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);

		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());
		$this->assertStringContainsString('sites/' . $this->to_blog_id . '/', get_option('theme_mods_test')['logo']);

		restore_current_blog();
	}

	/**
	 * An attachment the adapter moved before the run stopped (so no prefix was
	 * stored) is recovered by the next run, although no adapter claims it any more.
	 */
	public function test_attachment_moved_before_stop_is_recovered() {

		$from_url = 'https://cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/image.jpg';

		$this->adapter->stop_after_move = true;

		$this->assertWPError(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));

		switch_to_blog($this->to_blog_id);

		// Moved, but its references still use the template URL and nothing is pending.
		$this->assertStringContainsString('sites/' . $this->to_blog_id . '/', get_post_meta($this->attachment_id, 'stub_path', true));
		$this->assertSame(['logo' => $from_url], get_option('theme_mods_test'));
		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());
		$this->assertFalse($this->adapter->supports($this->attachment_id));

		restore_current_blog();

		$this->adapter->stop_after_move = false;

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertCount(1, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);

		$this->assertSame(
			['logo' => 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/image.jpg'],
			get_option('theme_mods_test')
		);
		$this->assertSame($this->to_blog_id, (int) get_post_meta($this->attachment_id, Media_Offload_Copier::COPIED_META, true));
		$this->assertSame('', get_post_meta($this->attachment_id, Media_Offload_Copier::SOURCE_URL_META, true));

		restore_current_blog();
	}

	/**
	 * A clone does not apply pending prefixes inherited from its template's options.
	 */
	public function test_inherited_pending_rewrites_are_ignored() {

		switch_to_blog($this->from_blog_id);

		update_option(
			Media_Offload_Copier::PENDING_REWRITES_OPTION,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Same encoding the copier stores.
			base64_encode((string) wp_json_encode([
				'blog' => $this->from_blog_id,
				'map'  => ['a/' => 'b/'],
			]))
		);

		$this->assertSame(['a/' => 'b/'], Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();

		switch_to_blog($this->to_blog_id);

		update_option(Media_Offload_Copier::PENDING_REWRITES_OPTION, get_blog_option($this->from_blog_id, Media_Offload_Copier::PENDING_REWRITES_OPTION));

		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();
	}

	/**
	 * A re-offload request that fails after the offload meta was reset is retried.
	 */
	public function test_local_reoffload_failure_is_retried() {

		remove_all_filters('wu_duplicate_media_adapters');

		add_filter(
			'wu_duplicate_media_adapters',
			function ($adapters) {
				$adapters[] = new \WP_Ultimo\Duplication\Local_Reoffload_Adapter(['my_offloaded', 'my_path']);

				return $adapters;
			}
		);

		switch_to_blog($this->to_blog_id);

		$uploads = wp_get_upload_dir();

		wp_mkdir_p($uploads['basedir'] . '/2026/11');
		file_put_contents($uploads['basedir'] . '/2026/11/local.jpg', 'bytes'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Local',
			]
		);

		update_post_meta($attachment, '_wp_attached_file', '2026/11/local.jpg');
		update_post_meta($attachment, 'my_offloaded', '1');
		update_post_meta($attachment, 'my_path', 'sites/' . $this->from_blog_id . '/2026/11');

		restore_current_blog();

		$queued  = [];
		$failing = static function () {
			throw new \RuntimeException('Queue unavailable');
		};

		add_action('wu_duplicate_media_reoffload', $failing);

		$this->assertWPError(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));

		remove_action('wu_duplicate_media_reoffload', $failing);

		add_action(
			'wu_duplicate_media_reoffload',
			function ($attachment_id) use (&$queued) {
				$queued[] = $attachment_id;
			}
		);

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertSame([$attachment], $queued);

		switch_to_blog($this->to_blog_id);

		$this->assertSame('', get_post_meta($attachment, \WP_Ultimo\Duplication\Local_Reoffload_Adapter::PENDING_META, true));
		$this->assertSame('', get_post_meta($attachment, 'my_offloaded', true));

		wp_delete_file($uploads['basedir'] . '/2026/11/local.jpg');

		restore_current_blog();
	}

	/**
	 * Without the clone's local file (template file copying off) the local re-offload adapter leaves the offload meta alone.
	 */
	public function test_local_reoffload_without_local_file_keeps_offload_meta() {

		remove_all_filters('wu_duplicate_media_adapters');

		add_filter(
			'wu_duplicate_media_adapters',
			function ($adapters) {
				$adapters[] = new \WP_Ultimo\Duplication\Local_Reoffload_Adapter(['my_offloaded', 'my_path']);

				return $adapters;
			}
		);

		switch_to_blog($this->to_blog_id);

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Missing local file',
			]
		);

		update_post_meta($attachment, '_wp_attached_file', '2026/11/missing.jpg');
		update_post_meta($attachment, 'my_offloaded', '1');
		update_post_meta($attachment, 'my_path', 'sites/' . $this->from_blog_id . '/2026/11');

		restore_current_blog();

		$queued = 0;

		add_action(
			'wu_duplicate_media_reoffload',
			function () use (&$queued) {
				++$queued;
			}
		);

		$this->assertTrue(Media_Offload_Copier::get_instance()->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertSame(0, $queued);

		switch_to_blog($this->to_blog_id);

		$this->assertSame('1', get_post_meta($attachment, 'my_offloaded', true));
		$this->assertSame('sites/' . $this->from_blog_id . '/2026/11', get_post_meta($attachment, 'my_path', true));

		restore_current_blog();
	}

	/**
	 * The Advanced Media Offloader adapter refuses an attachment whose objects cannot be listed.
	 */
	public function test_amo_adapter_rejects_empty_object_inventory() {

		$copies = 0;

		add_filter(
			'wu_duplicate_media_copy_object',
			function () use (&$copies) {
				++$copies;

				return true;
			}
		);

		switch_to_blog($this->to_blog_id);

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'No metadata',
			]
		);

		$source_path = 'networks/1/sites/' . $this->from_blog_id . '/2026/11';

		update_post_meta($attachment, 'advmo_offloaded', '1');
		update_post_meta($attachment, 'advmo_path', $source_path);

		$adapter = new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter();

		$this->assertTrue($adapter->supports($attachment));

		$result = $adapter->copy($this->from_blog_id, $this->to_blog_id, $attachment, $attachment);

		$this->assertWPError($result);
		$this->assertSame('media_offload_no_objects', $result->get_error_code());
		$this->assertSame($source_path, get_post_meta($attachment, 'advmo_path', true));
		$this->assertSame(0, $copies);

		restore_current_blog();
	}

	/**
	 * The copied attachment keeps the trailing slash Advanced Media Offloader appends file names to.
	 */
	public function test_amo_adapter_keeps_trailing_slash_on_copied_path() {

		$keys = [];

		add_filter(
			'wu_duplicate_media_copy_object',
			function ($result, $source_key, $destination_key) use (&$keys) {
				$keys[] = $destination_key;

				return true;
			},
			10,
			3
		);

		switch_to_blog($this->to_blog_id);

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'With metadata',
			]
		);

		update_post_meta($attachment, '_wp_attached_file', '2026/11/photo.jpg');
		update_post_meta($attachment, 'advmo_offloaded', '1');
		update_post_meta($attachment, 'advmo_path', 'networks/1/sites/' . $this->from_blog_id . '/2026/11/');

		$adapter = new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter();

		$this->assertTrue($adapter->copy($this->from_blog_id, $this->to_blog_id, $attachment, $attachment));

		$expected = 'networks/1/sites/' . $this->to_blog_id . '/2026/11/';

		$this->assertSame($expected, get_post_meta($attachment, 'advmo_path', true));
		$this->assertSame($expected . 'photo.jpg', $keys[0]);

		restore_current_blog();
	}

	/**
	 * Create an Advanced Media Offloader attachment in the clone that still points at the template.
	 *
	 * @param string $file File name.
	 * @return int Attachment ID.
	 */
	private function create_amo_attachment(string $file): int {

		switch_to_blog($this->to_blog_id);

		$attachment = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => $file,
			]
		);

		update_post_meta($attachment, '_wp_attached_file', '2026/11/' . $file);
		update_post_meta($attachment, 'advmo_offloaded', '1');
		update_post_meta($attachment, 'advmo_bucket', 'bucket');
		update_post_meta($attachment, 'advmo_path', 'networks/1/sites/' . $this->from_blog_id . '/2026/11/');

		restore_current_blog();

		return (int) $attachment;
	}

	/**
	 * The bulk handler receives the objects of several attachments in one call; the per-object filter is not used.
	 */
	public function test_amo_adapter_copies_attachments_through_bulk_handler() {

		$first  = $this->create_amo_attachment('one.jpg');
		$second = $this->create_amo_attachment('two.jpg');
		$calls  = [];
		$single = 0;

		add_filter(
			'wu_duplicate_media_copy_objects',
			function ($result, $pairs, $context) use (&$calls) {
				$calls[] = [$pairs, $context];

				return true;
			},
			10,
			3
		);
		add_filter(
			'wu_duplicate_media_copy_object',
			function () use (&$single) {
				++$single;

				return true;
			}
		);

		switch_to_blog($this->to_blog_id);

		$results = (new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter())->copy_attachments($this->from_blog_id, $this->to_blog_id, [$first, $second]);

		$expected = 'networks/1/sites/' . $this->to_blog_id . '/2026/11/';

		$this->assertSame([
			$first  => true,
			$second => true,
		], $results);
		$this->assertSame($expected, get_post_meta($first, 'advmo_path', true));
		$this->assertSame($expected, get_post_meta($second, 'advmo_path', true));

		restore_current_blog();

		$this->assertCount(1, $calls);
		$this->assertSame(
			[
				'networks/1/sites/' . $this->from_blog_id . '/2026/11/one.jpg' => $expected . 'one.jpg',
				'networks/1/sites/' . $this->from_blog_id . '/2026/11/two.jpg' => $expected . 'two.jpg',
			],
			$calls[0][0]
		);
		$this->assertSame('bucket', $calls[0][1]['bucket']);
		$this->assertSame([$first, $second], $calls[0][1]['attachment_ids']);
		$this->assertSame(0, $single);
	}

	/**
	 * One failed object fails only its own attachment, whose path stays unchanged.
	 */
	public function test_amo_adapter_bulk_partial_failure_keeps_failed_path() {

		$first  = $this->create_amo_attachment('one.jpg');
		$second = $this->create_amo_attachment('two.jpg');
		$source = 'networks/1/sites/' . $this->from_blog_id . '/2026/11/';

		add_filter(
			'wu_duplicate_media_copy_objects',
			function ($result, $pairs) use ($source) {
				$results = array_fill_keys(array_keys($pairs), true);

				$results[ $source . 'two.jpg' ] = new \WP_Error('stub_copy_failed', 'Stub copy failed');

				return $results;
			},
			10,
			2
		);

		switch_to_blog($this->to_blog_id);

		$results = (new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter())->copy_attachments($this->from_blog_id, $this->to_blog_id, [$first, $second]);

		$this->assertTrue($results[ $first ]);
		$this->assertWPError($results[ $second ]);
		$this->assertSame('stub_copy_failed', $results[ $second ]->get_error_code());
		$this->assertSame('networks/1/sites/' . $this->to_blog_id . '/2026/11/', get_post_meta($first, 'advmo_path', true));
		$this->assertSame($source, get_post_meta($second, 'advmo_path', true));

		restore_current_blog();
	}

	/**
	 * A source object sent to two destinations is copied to both, in separate bulk calls.
	 */
	public function test_amo_adapter_bulk_copies_shared_source_to_each_destination() {

		$first  = $this->create_amo_attachment('same.jpg');
		$second = $this->create_amo_attachment('same.jpg');
		$copies = [];

		add_filter(
			'wu_duplicate_media_destination_path',
			fn($destination, $source, $from, $to, $attachment) => $destination . '/a' . $attachment,
			10,
			5
		);
		add_filter(
			'wu_duplicate_media_copy_objects',
			function ($result, $pairs) use (&$copies) {
				$copies[] = $pairs;

				return true;
			},
			10,
			2
		);

		switch_to_blog($this->to_blog_id);

		$results = (new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter())->copy_attachments($this->from_blog_id, $this->to_blog_id, [$first, $second]);

		$this->assertSame([
			$first  => true,
			$second => true,
		], $results);
		$this->assertStringEndsWith('/a' . $first . '/', get_post_meta($first, 'advmo_path', true));
		$this->assertStringEndsWith('/a' . $second . '/', get_post_meta($second, 'advmo_path', true));

		restore_current_blog();

		$this->assertCount(2, $copies);
	}

	/**
	 * A per-object handler that throws fails only that attachment; the next one is still copied.
	 */
	public function test_amo_adapter_fallback_exception_fails_only_its_attachment() {

		$first  = $this->create_amo_attachment('one.jpg');
		$second = $this->create_amo_attachment('two.jpg');

		add_filter(
			'wu_duplicate_media_copy_object',
			function ($result, $source_key) {
				if (str_ends_with($source_key, 'one.jpg')) {
					throw new \RuntimeException('Handler failed');
				}

				return true;
			},
			10,
			2
		);

		switch_to_blog($this->to_blog_id);

		$results = (new \WP_Ultimo\Duplication\Advanced_Media_Offloader_Adapter())->copy_attachments($this->from_blog_id, $this->to_blog_id, [$first, $second]);

		$this->assertWPError($results[ $first ]);
		$this->assertSame('media_offload_copy_handler_exception', $results[ $first ]->get_error_code());
		$this->assertTrue($results[ $second ]);
		$this->assertSame('networks/1/sites/' . $this->to_blog_id . '/2026/11/', get_post_meta($second, 'advmo_path', true));

		restore_current_blog();
	}

	/**
	 * Async mode records a pending copy and defers the work to the background job.
	 */
	public function test_async_mode_defers_copy_to_background_job() {

		if ( ! function_exists('as_enqueue_async_action')) {
			$this->markTestSkipped('Action Scheduler is not loaded');
		}

		add_filter('wu_duplicate_media_async', '__return_true');

		$copier = Media_Offload_Copier::get_instance();

		$this->assertTrue($copier->copy_media($this->from_blog_id, $this->to_blog_id));
		$this->assertCount(0, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);
		$this->assertSame('pending', Media_Offload_Copier::get_status()['state']);
		restore_current_blog();

		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		$this->assertCount(1, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);

		$status = Media_Offload_Copier::get_status();

		$this->assertSame('done', $status['state']);
		$this->assertSame(1, $status['copied']);
		$this->assertSame(
			['logo' => 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/image.jpg'],
			get_option('theme_mods_test')
		);

		restore_current_blog();

		// A duplicate action for a finished copy does nothing.
		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		$this->assertCount(1, $this->adapter->copied);
	}

	/**
	 * The URL rewrite waits until a pass examined every attachment.
	 */
	public function test_async_rewrite_waits_for_complete_pass() {

		if ( ! function_exists('as_enqueue_async_action')) {
			$this->markTestSkipped('Action Scheduler is not loaded');
		}

		$from_url = 'https://cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/';
		$to_url   = 'https://cdn.example.com/sites/' . $this->to_blog_id . '/2026/11/';

		switch_to_blog($this->to_blog_id);

		$second = wp_insert_post(
			[
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'Second',
			]
		);

		update_post_meta($second, 'stub_path', 'cdn.example.com/sites/' . $this->from_blog_id . '/2026/11/second.jpg');
		update_option('theme_mods_second', ['logo' => $from_url . 'second.jpg']);

		restore_current_blog();

		add_filter('wu_duplicate_media_async', '__return_true');
		add_filter('wu_duplicate_media_async_time_budget', '__return_zero');
		add_filter('wu_duplicate_media_copy_chunk_size', fn() => 1);

		$copier = Media_Offload_Copier::get_instance();

		$copier->copy_media($this->from_blog_id, $this->to_blog_id);
		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		// First attachment copied, second not reached: nothing rewritten yet.
		$this->assertCount(1, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);
		$this->assertSame(['logo' => $from_url . 'image.jpg'], get_option('theme_mods_test'));
		$this->assertSame(['logo' => $from_url . 'second.jpg'], get_option('theme_mods_second'));
		$this->assertSame('running', Media_Offload_Copier::get_status()['state']);
		restore_current_blog();

		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		$this->assertCount(2, $this->adapter->copied);

		switch_to_blog($this->to_blog_id);
		$this->assertSame(['logo' => $to_url . 'image.jpg'], get_option('theme_mods_test'));
		$this->assertSame(['logo' => $to_url . 'second.jpg'], get_option('theme_mods_second'));
		$this->assertSame('done', Media_Offload_Copier::get_status()['state']);
		restore_current_blog();
	}

	/**
	 * A failed background rewrite retries the round and finishes after it succeeds.
	 */
	public function test_async_failed_database_rewrite_is_retried() {

		if ( ! function_exists('as_enqueue_async_action')) {
			$this->markTestSkipped('Action Scheduler is not loaded');
		}

		global $wpdb;

		add_filter('wu_duplicate_media_async', '__return_true');
		add_filter('wu_duplicate_media_async_max_attempts', fn() => 2);

		$failed     = false;
		$to_blog_id = $this->to_blog_id;
		$break      = static function ($query) use (&$failed, $wpdb, $to_blog_id) {
			if ( ! $failed && str_starts_with($query, "UPDATE `{$wpdb->options}` SET `option_value`") && str_contains($query, 'sites/' . $to_blog_id . '/')) {
				$failed = true;

				return str_replace($wpdb->options, $wpdb->options . '_missing', $query);
			}

			return $query;
		};

		add_filter('query', $break);

		$copier = Media_Offload_Copier::get_instance();

		$copier->copy_media($this->from_blog_id, $this->to_blog_id);
		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		remove_filter('query', $break);

		switch_to_blog($this->to_blog_id);

		$status = Media_Offload_Copier::get_status();

		$this->assertSame('pending', $status['state']);
		$this->assertSame(1, $status['attempts']);
		$this->assertNotEmpty(Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();

		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		switch_to_blog($this->to_blog_id);

		$this->assertSame('done', Media_Offload_Copier::get_status()['state']);
		$this->assertSame([], Media_Offload_Copier::get_pending_rewrites());

		restore_current_blog();
	}

	/**
	 * A failed attachment is retried by later rounds, then the copy is marked failed.
	 */
	public function test_async_failure_is_retried_then_marked_failed() {

		if ( ! function_exists('as_enqueue_async_action')) {
			$this->markTestSkipped('Action Scheduler is not loaded');
		}

		add_filter('wu_duplicate_media_async', '__return_true');
		add_filter('wu_duplicate_media_async_max_attempts', fn() => 2);

		$this->adapter->fail = true;

		$copier = Media_Offload_Copier::get_instance();

		$copier->copy_media($this->from_blog_id, $this->to_blog_id);
		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		switch_to_blog($this->to_blog_id);
		$status = Media_Offload_Copier::get_status();
		$this->assertSame('pending', $status['state']);
		$this->assertSame(1, $status['attempts']);
		restore_current_blog();

		$copier->run_async_pass($this->from_blog_id, $this->to_blog_id);

		switch_to_blog($this->to_blog_id);
		$status = Media_Offload_Copier::get_status();
		$this->assertSame('failed', $status['state']);
		$this->assertSame(1, $status['failed']);
		$this->assertArrayHasKey($this->attachment_id, $status['failures']);
		restore_current_blog();
	}
}
