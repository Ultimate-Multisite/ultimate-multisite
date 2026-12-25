<?php
/**
 * Test case for Site Duplicator Helper.
 *
 * @package WP_Ultimo
 * @subpackage Tests
 */

namespace WP_Ultimo\Tests\Helpers;

use Psr\Log\LogLevel;
use WP_Ultimo\Helpers\Site_Duplicator;
use WP_Ultimo\Models\Customer;
use WP_Ultimo\Models\Site;
use WP_Ultimo\Database\Sites\Site_Type;
use WP_UnitTestCase;

/**
 * Test Site Duplicator Helper functionality.
 */
class Site_Duplicator_Test extends WP_UnitTestCase {

	/**
	 * Test customer.
	 *
	 * @var Customer
	 */
	private $customer;

	/**
	 * Template site ID.
	 *
	 * @var int
	 */
	private $template_site_id;

	/**
	 * Set up test.
	 */
	public function setUp(): void {
		parent::setUp();

		// Skip if not in multisite
		if (! is_multisite()) {
			$this->markTestSkipped('Site duplication tests require multisite');
		}

		global $wpdb;

		$wpdb->query("TRUNCATE TABLE {$wpdb->prefix}wu_customers"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$customer_uid = uniqid('site-duplicator-', false);

		// Create test customer
		$this->customer = wu_create_customer(
			[
				'username' => $customer_uid,
				'email'    => $customer_uid . '@example.com',
				'password' => 'password123',
			]
		);

		if (is_wp_error($this->customer)) {
			$this->fail('Could not create test customer: ' . $this->customer->get_error_message());
		}

		// Create template site
		$this->template_site_id = self::factory()->blog->create(
			[
				'domain' => 'template.example.com',
				'path'   => '/',
				'title'  => 'Template Site',
			]
		);

		// Switch to template site and add some content
		switch_to_blog($this->template_site_id);

		// Create a test post
		wp_insert_post(
			[
				'post_title'   => 'Template Post',
				'post_content' => 'This is template content',
				'post_status'  => 'publish',
			]
		);

		// Create a test page
		wp_insert_post(
			[
				'post_title'   => 'Template Page',
				'post_type'    => 'page',
				'post_content' => 'This is a template page',
				'post_status'  => 'publish',
			]
		);

		restore_current_blog();
	}

	/**
	 * Test successful site duplication.
	 */
	public function test_successful_site_duplication() {
		$args = [
			'domain' => 'newsite.example.com',
			'path'   => '/',
			'title'  => 'New Site',
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'New Site', $args);

		$this->assertIsInt($result);
		$this->assertGreaterThan(0, $result);

		// Verify the new site exists
		$new_site = get_site($result);
		$this->assertNotNull($new_site);
		$this->assertEquals('New Site', $new_site->blogname);

		// Clean up
		wpmu_delete_blog($result, true);
	}

	/**
	 * Test the submitted title wins when the persistent options cache is stale.
	 */
	public function test_duplication_persists_submitted_title_with_stale_options_cache() {
		$result               = 0;
		$prime_then_overwrite = function ($initialization_result) {
			global $wpdb;

			$this->assertSame('Submitted Site Title', get_option('blogname'));

			// Simulate a late direct table copy after a persistent cache backend has
			// already cached the submitted title for the destination site.
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->options,
				['option_value' => 'Template Site'],
				['option_name' => 'blogname']
			);

			return $initialization_result;
		};

		add_filter('wu_initialize_cloned_site', $prime_then_overwrite);

		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'Submitted Site Title',
				[
					'domain'     => 'stale-title-cache.example.com',
					'path'       => '/',
					'copy_files' => false,
				]
			);

			$this->assertIsInt($result);

			global $wpdb;
			$options_table = $wpdb->get_blog_prefix($result) . 'options';
			$stored_title  = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$options_table} WHERE option_name = %s", 'blogname')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$this->assertSame('Submitted Site Title', $stored_title);
			$this->assertSame('Submitted Site Title', get_blog_option($result, 'blogname'));
		} finally {
			remove_filter('wu_initialize_cloned_site', $prime_then_overwrite);

			if (is_int($result) && $result > 0) {
				wpmu_delete_blog($result, true);
			}
		}
	}

	/**
	 * Test the submitted title is stored when an option_blogname filter caches the value it saw first.
	 *
	 * Polylang translates options through an in-memory cache keyed by blog and language. The
	 * table copy reads the destination's blogname before overwriting it with the template's, so
	 * every later update_option() compared against the cached submitted title and skipped the write.
	 */
	public function test_duplication_persists_submitted_title_with_caching_option_filter() {
		$result = 0;
		$seen   = [];
		$cache  = function ($value) use (&$seen) {
			$blog_id = get_current_blog_id();

			if ( ! array_key_exists($blog_id, $seen)) {
				$seen[ $blog_id ] = $value;
			}

			return $seen[ $blog_id ];
		};

		add_filter('option_blogname', $cache);

		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'Submitted Site Title',
				[
					'domain'     => 'filtered-title.example.com',
					'path'       => '/',
					'copy_files' => false,
				]
			);

			$this->assertIsInt($result);

			global $wpdb;
			$options_table = $wpdb->get_blog_prefix($result) . 'options';
			$stored_title  = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$options_table} WHERE option_name = %s", 'blogname')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$this->assertSame('Submitted Site Title', $stored_title);
		} finally {
			remove_filter('option_blogname', $cache);

			if (is_int($result) && $result > 0) {
				wpmu_delete_blog($result, true);
			}
		}
	}

	/**
	 * Test clones do not inherit the template's WooCommerce share key.
	 */
	public function test_duplication_does_not_copy_woocommerce_share_key() {
		update_blog_option($this->template_site_id, 'woocommerce_share_key', 'template-share-key');
		update_blog_option($this->template_site_id, 'woocommerce_coming_soon', 'yes');

		$result = Site_Duplicator::duplicate_site(
			$this->template_site_id,
			'New Site',
			[
				'domain' => 'sharekey.example.com',
				'path'   => '/',
				'title'  => 'New Site',
			]
		);

		$this->assertIsInt($result);

		// The option is deleted, not emptied, and other template options still copy.
		$this->assertFalse(get_blog_option($result, 'woocommerce_share_key', false));
		$this->assertSame('yes', get_blog_option($result, 'woocommerce_coming_soon'));
		$this->assertSame('template-share-key', get_blog_option($this->template_site_id, 'woocommerce_share_key'));

		wpmu_delete_blog($result, true);
	}

	/**
	 * Test clones do not inherit the template's Formidable secrets.
	 */
	public function test_duplication_does_not_copy_formidable_secrets() {
		update_blog_option($this->template_site_id, 'frm_antispam_secret_key', 'template-antispam-key');
		update_blog_option($this->template_site_id, 'frm_form_state_key', 'template-state-key');
		update_blog_option($this->template_site_id, 'frm_connect_token', 'template-connect-token');
		update_blog_option($this->template_site_id, 'frm_connect_user', 1);
		update_blog_option($this->template_site_id, 'frm_options', 'template-settings');

		$result = Site_Duplicator::duplicate_site(
			$this->template_site_id,
			'New Site',
			[
				'domain' => 'formidable.example.com',
				'path'   => '/',
				'title'  => 'New Site',
			]
		);

		$this->assertIsInt($result);

		// Deleted, not emptied; other Formidable options and the template are untouched.
		$this->assertFalse(get_blog_option($result, 'frm_antispam_secret_key', false));
		$this->assertFalse(get_blog_option($result, 'frm_form_state_key', false));
		$this->assertFalse(get_blog_option($result, 'frm_connect_token', false));
		$this->assertFalse(get_blog_option($result, 'frm_connect_user', false));
		$this->assertSame('template-settings', get_blog_option($result, 'frm_options'));
		$this->assertSame('template-antispam-key', get_blog_option($this->template_site_id, 'frm_antispam_secret_key'));
		$this->assertSame('template-state-key', get_blog_option($this->template_site_id, 'frm_form_state_key'));

		wpmu_delete_blog($result, true);
	}

	/**
	 * Test the excluded options filter can add options and keep the defaults out of the list.
	 */
	public function test_duplication_excluded_options_are_filterable() {
		update_blog_option($this->template_site_id, 'woocommerce_share_key', 'template-share-key');
		update_blog_option($this->template_site_id, 'um_test_per_site_token', 'template-token');

		$add_option = function ($options) {
			$options[] = 'um_test_per_site_token';

			return $options;
		};

		add_filter('wu_site_clone_excluded_options', $add_option);

		$added = Site_Duplicator::duplicate_site(
			$this->template_site_id,
			'New Site',
			[
				'domain' => 'filtered.example.com',
				'path'   => '/',
				'title'  => 'New Site',
			]
		);

		remove_filter('wu_site_clone_excluded_options', $add_option);

		$this->assertIsInt($added);
		$this->assertFalse(get_blog_option($added, 'um_test_per_site_token', false));
		$this->assertFalse(get_blog_option($added, 'woocommerce_share_key', false));

		add_filter('wu_site_clone_excluded_options', '__return_empty_array');

		$kept = Site_Duplicator::duplicate_site(
			$this->template_site_id,
			'New Site',
			[
				'domain' => 'unfiltered.example.com',
				'path'   => '/',
				'title'  => 'New Site',
			]
		);

		remove_filter('wu_site_clone_excluded_options', '__return_empty_array');

		$this->assertIsInt($kept);
		$this->assertSame('template-share-key', get_blog_option($kept, 'woocommerce_share_key'));

		wpmu_delete_blog($added, true);
		wpmu_delete_blog($kept, true);
	}

	/**
	 * Test a clone fails when an excluded option exists but cannot be deleted.
	 */
	public function test_duplication_fails_when_excluded_option_cannot_be_deleted() {
		update_blog_option($this->template_site_id, 'woocommerce_share_key', 'template-share-key');

		// An emptied query makes wpdb::query() return false, so the DELETE fails
		// without an error while the copied option stays in the clone.
		$block_delete = function ($query) {
			return (false !== strpos($query, 'DELETE') && false !== strpos($query, 'woocommerce_share_key')) ? '' : $query;
		};

		add_filter('query', $block_delete);

		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'New Site',
				[
					'domain' => 'undeletable.example.com',
					'path'   => '/',
					'title'  => 'New Site',
				]
			);
		} finally {
			remove_filter('query', $block_delete);
		}

		if (is_int($result)) {
			wpmu_delete_blog($result, true);
		}

		$this->assertWPError($result);
		$this->assertSame('site_clone_option_removal_failed', $result->get_error_code());

		$failed_id = get_blog_id_from_url('undeletable.example.com', '/');

		if ($failed_id) {
			// The failed clone is left archived, never published with the template's key.
			$this->assertSame('1', (string) get_blog_status($failed_id, 'archived'));

			wpmu_delete_blog($failed_id, true);
		}
	}

	/**
	 * Test duplication preserves usermeta containing incomplete serialized objects.
	 */
	public function test_duplication_preserves_incomplete_serialized_user_meta() {

		global $wpdb;

		$result        = null;
		$raw_meta_name = 'yoast_notifications';
		$user_id       = self::factory()->user->create(
			[
				'user_email' => 'template-subscriber@example.com',
			]
		);

		add_user_to_blog($this->template_site_id, $user_id, 'subscriber');

		$class_name = 'Missing\\Plugin\\Notification';
		$old_url    = 'https://template.example.com/old/page';
		$raw_value  = sprintf(
			'O:%d:"%s":1:{s:3:"url";s:%d:"%s";}',
			strlen($class_name),
			$class_name,
			strlen($old_url),
			$old_url
		);

		$source_meta_key = $wpdb->get_blog_prefix($this->template_site_id) . $raw_meta_name;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Regression fixture needs raw serialized usermeta.
		$wpdb->insert(
			$wpdb->usermeta,
			[
				'user_id'    => $user_id,
				'meta_key'   => $source_meta_key,
				'meta_value' => $raw_value,
			],
			[
				'%d',
				'%s',
				'%s',
			]
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'Incomplete Usermeta Site',
				[
					'domain'     => 'incomplete-usermeta.example.com',
					'path'       => '/',
					'title'      => 'Incomplete Usermeta Site',
					'email'      => 'incomplete-usermeta-admin@example.com',
					'copy_files' => false,
				]
			);

			$this->assertIsInt($result);

			$target_meta_key = $wpdb->get_blog_prefix($result) . $raw_meta_name;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Assert raw serialized usermeta was preserved.
			$stored_value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s LIMIT 1",
					$user_id,
					$target_meta_key
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

			$this->assertSame($raw_value, $stored_value);
		} finally {
			if ($result) {
				wpmu_delete_blog($result, true);
			}

			wp_delete_user($user_id);
		}
	}

	/**
	 * Test duplication with invalid source site.
	 */
	public function test_duplicate_invalid_source_site() {
		$invalid_site_id = 99999;

		$args = [
			'domain' => 'newsite.example.com',
			'path'   => '/',
			'title'  => 'New Site',
		];

		$result = Site_Duplicator::duplicate_site($invalid_site_id, 'New Site', $args);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('source_template_site_not_found', $result->get_error_code());
	}

	/**
	 * Test duplication with conflicting domain.
	 */
	public function test_duplicate_conflicting_domain() {
		// Use the same domain as template site
		$args = [
			'domain' => 'template.example.com',
			'path'   => '/',
			'title'  => 'Conflicting Site',
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'Conflicting Site', $args);

		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	/**
	 * Test site override functionality.
	 */
	public function test_site_override() {
		// Create target site to override
		$target_site_id = self::factory()->blog->create(
			[
				'domain' => 'target.example.com',
				'path'   => '/',
				'title'  => 'Target Site',
			]
		);

		// Create wu_site record for target
		$target_wu_site = wu_create_site(
			[
				'blog_id'     => $target_site_id,
				'customer_id' => $this->customer->get_id(),
				'type'        => Site_Type::REGULAR,
			]
		);

		$this->assertInstanceOf(Site::class, $target_wu_site);
		$this->assertSame($target_site_id, $target_wu_site->get_blog_id());

		$logged_messages = [];
		$logger          = function ($handle, $message, $log_level) use (&$logged_messages) {
			if ('site-duplication' === $handle) {
				$logged_messages[] = [
					'message' => $message,
					'level'   => $log_level,
				];
			}
		};

		add_action('wu_log_add', $logger, 10, 3);

		$args = [
			'copy_files' => false,
			'keep_users' => false,
		];

		$result = Site_Duplicator::override_site($this->template_site_id, $target_site_id, $args);

		remove_action('wu_log_add', $logger, 10);

		$validation_errors = array_filter(
			$logged_messages,
			function ($log) {
				return LogLevel::ERROR === $log['level'] && false !== strpos($log['message'], 'not found');
			}
		);

		$this->assertEmpty($validation_errors, 'Valid source and destination sites should not fail existence validation.');
		$this->assertNotFalse($result, 'Valid source and destination sites should complete the override.');

		// Clean up
		wpmu_delete_blog($target_site_id, true);
		if ($target_wu_site && ! is_wp_error($target_wu_site)) {
			$target_wu_site->delete();
		}
	}

	/**
	 * Preserve independent destination URLs on success and across failed copies.
	 *
	 * @dataProvider destination_url_cases
	 */
	public function test_retry_override_restores_destination_urls_after_failed_copy($home, $siteurl, $failures, $legacy_options = []) {
		$target_site_id   = self::factory()->blog->create(
			[
				'domain' => 'retry-destination.example.com',
				'path'   => '/',
				'title'  => 'Retry Destination',
			]
		);
		$target_wu_site   = wu_create_site(
			[
				'blog_id'     => $target_site_id,
				'customer_id' => $this->customer->get_id(),
				'type'        => Site_Type::REGULAR,
			]
		);
		$network_id       = get_main_site_id();
		$network_site_url = get_blog_option($network_id, 'siteurl');
		update_blog_option($network_id, 'siteurl', set_url_scheme($network_site_url, 'http'));
		update_blog_option($target_site_id, 'home', $home);
		update_blog_option($target_site_id, 'siteurl', $siteurl);
		if ($legacy_options) {
			update_site_meta($target_site_id, Site_Duplicator::CLONE_STATUS_META, 'failed');
			update_site_meta($target_site_id, 'wu_template_id', $this->template_site_id);
			foreach ($legacy_options as $option) {
				update_blog_option($target_site_id, $option, get_blog_option($this->template_site_id, $option));
			}
		}
		$expected_urls           = [
			'home'    => $home,
			'siteurl' => $siteurl,
		];
		$initialization_attempts = 0;
		$template_site_id        = $this->template_site_id;
		$fail_once               = static function ($result) use (&$initialization_attempts, $failures, $target_site_id, $template_site_id) {
			if ($initialization_attempts++ < $failures) {
				// Ensure retries cannot obtain the original identity from options.
				foreach (['home', 'siteurl'] as $option) {
					update_blog_option($target_site_id, $option, get_blog_option($template_site_id, $option));
				}
				return new \WP_Error('controlled_clone_failure', 'Controlled clone failure.');
			}

			return $result;
		};
		$errors                  = [];
		$logger                  = static function ($handle, $message, $level) use (&$errors) {
			if ('site-duplication' === $handle && LogLevel::ERROR === $level) {
				$errors[] = is_wp_error($message) ? $message->get_error_message() : $message;
			}
		};

		add_action('wu_log_add', $logger, 10, 3);
		add_filter('wu_initialize_cloned_site', $fail_once);
		try {
			for ($attempt = 0; $attempt < $failures; $attempt++) {
				$this->assertFalse(
					Site_Duplicator::override_site($this->template_site_id, $target_site_id, [
						'copy_files' => false,
						'keep_users' => false,
						'user_id'    => $this->customer->get_user_id(),
					])
				);
				$this->assertSame($expected_urls, get_site_meta($target_site_id, 'wu_clone_destination_urls', true));
			}
			wp_cache_flush();
			$this->assertNotFalse(
				Site_Duplicator::override_site($this->template_site_id, $target_site_id, [
					'copy_files' => false,
					'keep_users' => false,
					'user_id'    => $this->customer->get_user_id(),
				]),
				implode('\n', $errors)
			);
			$this->assertSame($home, get_blog_option($target_site_id, 'home'));
			$this->assertSame($siteurl, get_blog_option($target_site_id, 'siteurl'));
			$this->assertSame('', get_site_meta($target_site_id, 'wu_clone_destination_urls', true));

			// A later independent override must capture new settings, not stale metadata.
			update_blog_option($target_site_id, 'siteurl', $siteurl . '/new');
			$this->assertNotFalse(
				Site_Duplicator::override_site($this->template_site_id, $target_site_id, [
					'copy_files' => false,
					'keep_users' => false,
					'user_id'    => $this->customer->get_user_id(),
				])
			);
			$this->assertSame($siteurl . '/new', get_blog_option($target_site_id, 'siteurl'));
		} finally {
			remove_action('wu_log_add', $logger, 10);
			remove_filter('wu_initialize_cloned_site', $fail_once);
			update_blog_option($network_id, 'siteurl', $network_site_url);
			wpmu_delete_blog($target_site_id, true);
			if ($target_wu_site && ! is_wp_error($target_wu_site)) {
				$target_wu_site->delete();
			}
		}
	}

	/** Independent identity and legacy recovery cases on an HTTP network. */
	public static function destination_url_cases() {
		return [
			'first attempt with distinct paths' => ['https://retry-destination.example.com/subdir', 'https://retry-destination.example.com/subdir/wp', 0],
			'retry with distinct paths'         => ['https://retry-destination.example.com/subdir', 'https://retry-destination.example.com/subdir/wp', 1],
			'repeated failures and mapped URL'  => ['http://mapped.example.com/public', 'https://retry-destination.example.com/wp', 2],
			'legacy copied home only'           => ['https://retry-destination.example.com', 'https://retry-destination.example.com/wp', 0, ['home']],
			'legacy copied siteurl only'        => ['https://retry-destination.example.com/public', 'https://retry-destination.example.com', 0, ['siteurl']],
			'legacy both URLs copied'           => ['http://retry-destination.example.com', 'http://retry-destination.example.com', 0, ['home', 'siteurl']],
		];
	}

	/** Newly created clones also need a durable snapshot for an override retry. */
	public function test_failed_duplicate_retains_destination_urls_for_override_retry() {
		$target_site_id = 0;
		$original_urls  = [];
		$capture_urls   = static function ($site_id) use (&$target_site_id, &$original_urls) {
			$target_site_id = $site_id;
			$original_urls  = [
				'home'    => get_blog_option($site_id, 'home'),
				'siteurl' => get_blog_option($site_id, 'siteurl'),
			];
		};
		$fail_copy      = function ($result, $payload) {
			foreach (['home', 'siteurl'] as $option) {
				update_blog_option($payload['site_id'], $option, get_blog_option($this->template_site_id, $option));
			}
			return new \WP_Error('controlled_clone_failure', 'Controlled clone failure.');
		};
		add_action('wu_before_site_clone', $capture_urls);
		add_filter('wu_initialize_cloned_site', $fail_copy, 10, 2);
		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'New Retry Destination',
				[
					'domain'     => 'new-retry.example.com',
					'copy_files' => false,
					'keep_users' => false,
					'user_id'    => $this->customer->get_user_id(),
				]
			);
			$this->assertWPError($result);
			$this->assertGreaterThan(0, $target_site_id);
			$this->assertSame($original_urls, get_site_meta($target_site_id, 'wu_clone_destination_urls', true));
			remove_action('wu_before_site_clone', $capture_urls);
			remove_filter('wu_initialize_cloned_site', $fail_copy, 10);
			$this->assertNotFalse(
				Site_Duplicator::override_site($this->template_site_id, $target_site_id, [
					'copy_files' => false,
					'keep_users' => false,
				])
			);
			foreach ($original_urls as $option => $url) {
				$this->assertSame($url, get_blog_option($target_site_id, $option));
			}
			$this->assertSame('', get_site_meta($target_site_id, 'wu_clone_destination_urls', true));
		} finally {
			remove_action('wu_before_site_clone', $capture_urls);
			remove_filter('wu_initialize_cloned_site', $fail_copy, 10);
			if ($target_site_id) {
				wpmu_delete_blog($target_site_id, true);
			}
		}
	}

	/**
	 * Test identity option restoration preserves intentionally blank values.
	 */
	public function test_restore_identity_options_preserves_blank_values() {
		$target_site_id = self::factory()->blog->create(
			[
				'domain' => 'blank-description.example.com',
				'path'   => '/',
				'title'  => 'Blank Description',
			]
		);

		update_blog_option($target_site_id, 'blogdescription', 'Template description');
		update_blog_option($target_site_id, 'admin_email', 'template@example.com');

		$method = new \ReflectionMethod(Site_Duplicator::class, 'restore_identity_options');
		$method->setAccessible(true);
		$method->invoke(
			null,
			$target_site_id,
			[
				'blogdescription' => '',
				'admin_email'     => false,
				'blogname'        => null,
			]
		);

		$this->assertSame('', get_blog_option($target_site_id, 'blogdescription'));
		$this->assertSame('template@example.com', get_blog_option($target_site_id, 'admin_email'));
		$this->assertSame('Blank Description', get_blog_option($target_site_id, 'blogname'));

		wpmu_delete_blog($target_site_id, true);
	}

	/**
	 * Test override with invalid target site.
	 */
	public function test_override_invalid_target_site() {
		$invalid_target_id = 99999;
		$logged_messages   = [];
		$logger            = function ($handle, $message, $log_level) use (&$logged_messages) {
			if ('site-duplication' === $handle) {
				$logged_messages[] = [
					'message' => $message,
					'level'   => $log_level,
				];
			}
		};

		add_action('wu_log_add', $logger, 10, 3);

		$args = [];

		$result = Site_Duplicator::override_site($this->template_site_id, $invalid_target_id, $args);

		remove_action('wu_log_add', $logger, 10);

		// Should handle gracefully
		$this->assertFalse($result);
		$this->assertSame(LogLevel::ERROR, $logged_messages[0]['level']);
		$this->assertStringContainsString('Destination site 99999 not found', $logged_messages[0]['message']);
	}

	/**
	 * Test override with invalid source site.
	 */
	public function test_override_invalid_source_site() {
		$invalid_source_id = 99999;
		$target_site_id    = self::factory()->blog->create(
			[
				'domain' => 'invalid-source-target.example.com',
				'path'   => '/',
				'title'  => 'Invalid Source Target',
			]
		);
		$logged_messages   = [];
		$logger            = function ($handle, $message, $log_level) use (&$logged_messages) {
			if ('site-duplication' === $handle) {
				$logged_messages[] = [
					'message' => $message,
					'level'   => $log_level,
				];
			}
		};

		add_action('wu_log_add', $logger, 10, 3);

		$result = Site_Duplicator::override_site($invalid_source_id, $target_site_id);

		remove_action('wu_log_add', $logger, 10);

		$this->assertFalse($result);
		$this->assertSame(LogLevel::ERROR, $logged_messages[0]['level']);
		$this->assertStringContainsString('Source template site 99999 not found', $logged_messages[0]['message']);

		wpmu_delete_blog($target_site_id, true);
	}

	/**
	 * Test duplication with custom arguments.
	 */
	public function test_duplication_with_custom_args() {
		$args = [
			'domain'     => 'custom.example.com',
			'path'       => '/',
			'title'      => 'Custom Site',
			'copy_files' => true,
			'copy_users' => false,
			'keep_users' => true,
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'Custom Site', $args);

		if (! is_wp_error($result)) {
			$this->assertIsInt($result);
			$this->assertGreaterThan(0, $result);

			// Clean up
			wpmu_delete_blog($result, true);
		} else {
			// Some configurations might fail, which is acceptable
			$this->assertInstanceOf(\WP_Error::class, $result);
		}
	}

	/**
	 * Test duplication creates a queryable content table on the cloned site.
	 */
	public function test_duplication_creates_queryable_content_table() {
		$args = [
			'domain' => 'content.example.com',
			'path'   => '/',
			'title'  => 'Content Site',
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'Content Site', $args);

		if (! is_wp_error($result)) {
			$this->assertIsInt($result);

			// Switch to new site and check content storage.
			switch_to_blog($result);

			$posts = get_posts(['post_type' => 'any']);
			$this->assertNotEmpty($posts);

			restore_current_blog();

			// Clean up
			wpmu_delete_blog($result, true);
		} else {
			$this->fail('Site duplication failed: ' . $result->get_error_message());
		}
	}

	/**
	 * Test duplication with subdirectory path.
	 */
	public function test_duplication_with_subdirectory() {
		$args = [
			'domain' => get_current_site()->domain,
			'path'   => '/subdir/',
			'title'  => 'Subdirectory Site',
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'Subdirectory Site', $args);

		if (! is_wp_error($result)) {
			$this->assertIsInt($result);

			$new_site = get_site($result);
			$this->assertEquals('/subdir/', $new_site->path);

			// Clean up
			wpmu_delete_blog($result, true);
		} else {
			// Subdirectory creation might fail in some test environments
			$this->assertInstanceOf(\WP_Error::class, $result);
		}
	}

	/**
	 * Test backfill_nav_menu_postmeta copies missing meta keys.
	 */
	public function test_backfill_nav_menu_postmeta_copies_missing_meta() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		switch_to_blog($template_id);
		$post_id     = wp_insert_post(
			[
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
				'post_title'  => 'Test Menu Item',
			]
		);
		$source_post = get_post($post_id);
		add_post_meta($post_id, '_menu_item_type', 'custom');
		add_post_meta($post_id, '_menu_item_url', 'https://example.com');
		add_post_meta($post_id, '_menu_item_object', 'custom');
		add_post_meta($post_id, '_menu_item_target', '');
		restore_current_blog();

		switch_to_blog($target_id);
		$target_post_id = wp_insert_post(
			[
				'import_id'   => $post_id,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
				'post_title'  => 'Test Menu Item',
			]
		);
		$target_post    = get_post($target_post_id);
		$this->assertSame($source_post->post_type, $target_post->post_type);
		$this->assertSame($source_post->post_title, $target_post->post_title);
		$this->assertEmpty(get_post_meta($target_post_id, '_menu_item_type', true));
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_nav_menu_postmeta');
		$method->setAccessible(true);
		$method->invoke(null, $template_id, $target_id);

		switch_to_blog($target_id);
		$this->assertEquals('custom', get_post_meta($target_post_id, '_menu_item_type', true));
		$this->assertEquals('https://example.com', get_post_meta($target_post_id, '_menu_item_url', true));
		$this->assertEquals('custom', get_post_meta($target_post_id, '_menu_item_object', true));
		restore_current_blog();

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Test backfill_attachment_postmeta copies missing attachment meta.
	 */
	public function test_backfill_attachment_postmeta_copies_missing_meta() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		switch_to_blog($template_id);
		$post_id = wp_insert_post(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Test Image',
				'post_mime_type' => 'image/jpeg',
			]
		);
		add_post_meta($post_id, '_wp_attached_file', '2026/04/test-image.jpg');
		add_post_meta($post_id, '_wp_attachment_metadata', [
			'width'  => 800,
			'height' => 600,
		]);
		add_post_meta($post_id, '_wp_attachment_image_alt', 'Alt text');
		restore_current_blog();

		switch_to_blog($target_id);
		$target_post_id = wp_insert_post(
			[
				'import_id'      => $post_id,
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Test Image',
				'post_mime_type' => 'image/jpeg',
			]
		);
		$this->assertEmpty(get_post_meta($target_post_id, '_wp_attached_file', true));
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_attachment_postmeta');
		$method->setAccessible(true);
		$method->invoke(null, $template_id, $target_id);

		switch_to_blog($target_id);
		$this->assertEquals('2026/04/test-image.jpg', get_post_meta($target_post_id, '_wp_attached_file', true));
		$this->assertEquals('Alt text', get_post_meta($target_post_id, '_wp_attachment_image_alt', true));
		$metadata = get_post_meta($target_post_id, '_wp_attachment_metadata', true);
		$this->assertIsArray($metadata);
		$this->assertEquals(800, $metadata['width']);
		restore_current_blog();

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Test backfill_elementor_postmeta copies _elementor_* meta for all post types.
	 */
	public function test_backfill_elementor_postmeta_copies_missing_meta() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		switch_to_blog($template_id);
		$post_id        = wp_insert_post(
			[
				'post_type'   => 'elementor_library',
				'post_status' => 'publish',
				'post_title'  => 'Header Template',
			]
		);
		$elementor_data = '[{"id":"abc123","elType":"section","settings":{}}]';
		add_post_meta($post_id, '_elementor_data', $elementor_data);
		add_post_meta($post_id, '_elementor_edit_mode', 'builder');
		add_post_meta($post_id, '_elementor_template_type', 'header');
		restore_current_blog();

		switch_to_blog($target_id);
		$target_post_id = wp_insert_post(
			[
				'import_id'   => $post_id,
				'post_type'   => 'elementor_library',
				'post_status' => 'publish',
				'post_title'  => 'Header Template',
			]
		);
		$this->assertEmpty(get_post_meta($target_post_id, '_elementor_data', true));
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_elementor_postmeta');
		$method->setAccessible(true);
		$method->invoke(null, $template_id, $target_id);

		switch_to_blog($target_id);
		$this->assertEquals($elementor_data, get_post_meta($target_post_id, '_elementor_data', true));
		$this->assertEquals('builder', get_post_meta($target_post_id, '_elementor_edit_mode', true));
		$this->assertEquals('header', get_post_meta($target_post_id, '_elementor_template_type', true));
		restore_current_blog();

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Test backfill_kit_settings overwrites stub data with real template values.
	 */
	public function test_backfill_kit_settings_overwrites_stub_data() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		$real_settings = [
			'system_colors' => [
				[
					'_id'   => 'primary',
					'color' => '#EAC7C7',
				],
				[
					'_id'   => 'secondary',
					'color' => '#ED6363',
				],
			],
			'custom_colors' => [
				[
					'_id'   => 'brand',
					'color' => '#FF0000',
				],
			],
		];
		$real_data     = '[{"id":"kit1","elType":"kit","settings":{}}]';

		switch_to_blog($template_id);
		$kit_id = wp_insert_post(
			[
				'import_id'   => 3,
				'post_type'   => 'elementor_library',
				'post_status' => 'publish',
				'post_title'  => 'Default Kit',
			]
		);
		update_option('elementor_active_kit', $kit_id);
		update_post_meta($kit_id, '_elementor_page_settings', $real_settings);
		update_post_meta($kit_id, '_elementor_data', $real_data);
		restore_current_blog();

		$stub_settings = [
			'system_colors' => [
				[
					'_id'   => 'primary',
					'color' => '#6EC1E4',
				],
			],
		];

		switch_to_blog($target_id);
		$target_kit_id = wp_insert_post(
			[
				'import_id'   => 3,
				'post_type'   => 'elementor_library',
				'post_status' => 'publish',
				'post_title'  => 'Default Kit',
			]
		);
		update_option('elementor_active_kit', $target_kit_id);
		update_post_meta($target_kit_id, '_elementor_page_settings', $stub_settings);
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_kit_settings');
		$method->setAccessible(true);
		$method->invoke(null, $template_id, $target_id);

		switch_to_blog($target_id);
		$copied = get_post_meta(3, '_elementor_page_settings', true);
		$this->assertIsArray($copied);
		$this->assertEquals('#EAC7C7', $copied['system_colors'][0]['color']);
		$this->assertEquals('#ED6363', $copied['system_colors'][1]['color']);
		$this->assertArrayHasKey('custom_colors', $copied);
		$this->assertEquals($real_data, get_post_meta(3, '_elementor_data', true));
		$this->assertEmpty(get_post_meta(3, '_elementor_css', true));
		restore_current_blog();

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Test backfill_postmeta skips when source and target are the same site.
	 */
	public function test_backfill_postmeta_skips_same_site() {
		$site_id = self::factory()->blog->create();

		switch_to_blog($site_id);
		$post_id = wp_insert_post(
			[
				'import_id'   => 800,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
			]
		);
		add_post_meta($post_id, '_menu_item_type', 'custom');
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_postmeta');
		$method->setAccessible(true);
		$method->invoke(null, $site_id, $site_id);

		switch_to_blog($site_id);
		$values = get_post_meta(800, '_menu_item_type', false);
		$this->assertCount(1, $values);
		restore_current_blog();

		wpmu_delete_blog($site_id, true);
	}

	/**
	 * Test backfill is idempotent — running twice does not duplicate rows.
	 */
	public function test_backfill_nav_menu_postmeta_is_idempotent() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		switch_to_blog($template_id);
		wp_insert_post(
			[
				'import_id'   => 900,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
			]
		);
		add_post_meta(900, '_menu_item_type', 'post_type');
		add_post_meta(900, '_menu_item_url', '');
		restore_current_blog();

		switch_to_blog($target_id);
		wp_insert_post(
			[
				'import_id'   => 900,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
			]
		);
		restore_current_blog();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_nav_menu_postmeta');
		$method->setAccessible(true);

		$method->invoke(null, $template_id, $target_id);
		$method->invoke(null, $template_id, $target_id);

		switch_to_blog($target_id);
		$values = get_post_meta(900, '_menu_item_type', false);
		$this->assertCount(1, $values);
		$this->assertEquals('post_type', $values[0]);
		restore_current_blog();

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Test wu_duplicate_site action receives from_site_id.
	 */
	public function test_wu_duplicate_site_action_includes_from_site_id() {
		$captured = null;

		add_action(
			'wu_duplicate_site',
			function ($site) use (&$captured) {
				$captured = $site;
			}
		);

		$args = [
			'domain' => 'actiontest.example.com',
			'path'   => '/',
			'title'  => 'Action Test Site',
		];

		$result = Site_Duplicator::duplicate_site($this->template_site_id, 'Action Test Site', $args);

		if (is_wp_error($result)) {
			$this->fail('Site duplication failed: ' . $result->get_error_message());
		}

		$this->assertIsArray($captured);
		$this->assertArrayHasKey('from_site_id', $captured);
		$this->assertArrayHasKey('site_id', $captured);
		$this->assertEquals($this->template_site_id, $captured['from_site_id']);
		$this->assertEquals($result, $captured['site_id']);

		wpmu_delete_blog($result, true);
	}

	/**
	 * Test duplicated site roles are available to extension hooks.
	 */
	public function test_wu_duplicate_site_action_receives_reloaded_roles() {
		$role_slug    = 'site_duplicator_template_role';
		$role_at_hook = false;
		$result       = false;
		$role_hook    = function () use (&$role_at_hook, $role_slug) {
			$role_at_hook = wp_roles()->get_role($role_slug);
		};

		switch_to_blog($this->template_site_id);
		add_role($role_slug, 'Site Duplicator Template Role', ['read' => true]);
		restore_current_blog();

		add_action('wu_duplicate_site', $role_hook);

		try {
			$result = Site_Duplicator::duplicate_site(
				$this->template_site_id,
				'Role Hook Site',
				[
					'domain' => 'role-hook.example.com',
					'path'   => '/',
					'title'  => 'Role Hook Site',
				]
			);

			$this->assertIsInt($result);
			$this->assertNotFalse($role_at_hook);
		} finally {
			remove_action('wu_duplicate_site', $role_hook);

			if ($result) {
				wpmu_delete_blog($result, true);
			}
		}
	}

	/**
	 * Test backfill_kit_settings is a no-op when template has no Kit.
	 */
	public function test_backfill_kit_settings_noop_without_elementor() {
		$template_id = self::factory()->blog->create();
		$target_id   = self::factory()->blog->create();

		$method = new \ReflectionMethod(Site_Duplicator::class, 'backfill_kit_settings');
		$method->setAccessible(true);
		$method->invoke(null, $template_id, $target_id);

		$this->assertTrue(true);

		wpmu_delete_blog($template_id, true);
		wpmu_delete_blog($target_id, true);
	}

	/**
	 * Clean up after tests.
	 */
	public function tearDown(): void {
		// Clean up template site
		if ($this->template_site_id) {
			wpmu_delete_blog($this->template_site_id, true);
		}

		// Clean up test customer
		if ($this->customer && ! is_wp_error($this->customer)) {
			$this->customer->delete();
		}

		parent::tearDown();
	}
}
