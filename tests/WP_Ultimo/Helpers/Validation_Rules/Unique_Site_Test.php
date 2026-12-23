<?php
/**
 * Tests for the Unique_Site validation rule.
 *
 * @package WP_Ultimo\Tests
 */

namespace WP_Ultimo\Helpers\Validation_Rules;

use WP_Ultimo\Helpers\Validator;
use WP_UnitTestCase;

/**
 * Test class for the Unique_Site validation rule.
 */
class Unique_Site_Test extends WP_UnitTestCase {

	const ALT_DOMAIN = 'second-domain.example.net';

	/**
	 * Runs the unique_site rule through the real validator.
	 *
	 * @param string       $slug        Site URL slug.
	 * @param string|false $site_domain Selected base domain.
	 * @return bool True when the slug is accepted.
	 */
	private function passes(string $slug, $site_domain = false): bool {

		$data = ['site_url' => $slug];

		if ($site_domain) {
			$data['site_domain'] = $site_domain;
		}

		$validator = new Validator();

		$validator->validate($data, ['site_url' => 'unique_site']);

		return ! $validator->fails();
	}

	/**
	 * Creates a site at the domain/path built for a slug.
	 *
	 * @param string       $slug        Site URL slug.
	 * @param string|false $base_domain Base domain, false for the network domain.
	 */
	private function create_site_for_slug(string $slug, $base_domain = false): void {

		$d = wu_get_site_domain_and_path($slug, $base_domain);

		self::factory()->blog->create(
			[
				'domain' => $d->domain,
				'path'   => trailingslashit($d->path),
			]
		);
	}

	/**
	 * A name taken on the network domain is refused when no domain is selected.
	 */
	public function test_refuses_name_taken_on_network_domain(): void {

		$this->create_site_for_slug('uniq-net-taken');

		$this->assertFalse($this->passes('uniq-net-taken'));
	}

	/**
	 * A name taken only on the network domain is accepted on a secondary domain.
	 */
	public function test_accepts_name_taken_only_on_network_domain_for_secondary_domain(): void {

		$this->create_site_for_slug('uniq-net-only');

		$this->assertTrue($this->passes('uniq-net-only', self::ALT_DOMAIN));
	}

	/**
	 * A name taken on the selected secondary domain is refused.
	 */
	public function test_refuses_name_taken_on_selected_secondary_domain(): void {

		$this->create_site_for_slug('uniq-alt-taken', self::ALT_DOMAIN);

		$this->assertFalse($this->passes('uniq-alt-taken', self::ALT_DOMAIN));
	}

	/**
	 * A name taken only on the secondary domain is accepted on the network domain.
	 */
	public function test_accepts_name_taken_only_on_secondary_domain_for_network_domain(): void {

		$this->create_site_for_slug('uniq-alt-only', self::ALT_DOMAIN);

		$this->assertTrue($this->passes('uniq-alt-only'));
	}

	/**
	 * Selecting the network domain explicitly behaves like no selection.
	 */
	public function test_network_domain_selection_checks_network_domain(): void {

		global $current_site;

		$this->create_site_for_slug('uniq-explicit');

		$this->assertFalse($this->passes('uniq-explicit', $current_site->domain));
	}

	/**
	 * Name rules from core still apply on a secondary domain.
	 */
	public function test_name_rules_still_apply_on_secondary_domain(): void {

		$this->assertFalse($this->passes('a', self::ALT_DOMAIN));
		$this->assertFalse($this->passes('www', self::ALT_DOMAIN));
	}
}
