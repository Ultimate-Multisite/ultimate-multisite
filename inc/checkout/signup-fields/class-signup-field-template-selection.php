<?php
/**
 * Creates a cart with the parameters of the purchase being placed.
 *
 * @package WP_Ultimo
 * @subpackage Order
 * @since 2.0.0
 */

namespace WP_Ultimo\Checkout\Signup_Fields;

use WP_Ultimo\Checkout\Signup_Fields\Base_Signup_Field;
use WP_Ultimo\Managers\Field_Templates_Manager;
use WP_Ultimo\Models\Site;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Creates an cart with the parameters of the purchase being placed.
 *
 * @package WP_Ultimo
 * @subpackage Checkout
 * @since 2.0.0
 */
class Signup_Field_Template_Selection extends Base_Signup_Field {

	/**
	 * Returns the type of the field.
	 *
	 * @since 2.0.0
	 */
	public function get_type(): string {

		return 'template_selection';
	}

	/**
	 * Returns if this field should be present on the checkout flow or not.
	 *
	 * @since 2.0.0
	 */
	public function is_required(): bool {

		return false;
	}

	/**
	 * Requires the title of the field/element type.
	 *
	 * This is used on the Field/Element selection screen.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_title() {

		return __('Templates', 'ultimate-multisite');
	}

	/**
	 * Returns the description of the field/element.
	 *
	 * This is used as the title attribute of the selector.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_description() {

		return __('Adds a template selection section. This allows the customer to choose a pre-built site to be used as a template for the site being currently created.', 'ultimate-multisite');
	}

	/**
	 * Returns the tooltip of the field/element.
	 *
	 * This is used as the tooltip attribute of the selector.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_tooltip() {

		return __('Adds a template selection section. This allows the customer to choose a pre-built site to be used as a template for the site being currently created.', 'ultimate-multisite');
	}

	/**
	 * Returns the icon to be used on the selector.
	 *
	 * Can be either a dashicon class or a wu-dashicon class.
	 *
	 * @since 2.0.0
	 */
	public function get_icon(): string {

		return 'dashicons-wu-layout';
	}

	/**
	 * Returns the default values for the field-elements.
	 *
	 * This is passed through a wp_parse_args before we send the values
	 * to the method that returns the actual fields for the checkout form.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function defaults() {

		return [
			'template_selection_sites'                  => implode(',', wu_get_site_templates(['fields' => 'ids'])),
			'template_selection_type'                   => 'name',
			'template_selection_template'               => 'clean',
			'cols'                                      => 3,
			'hide_template_selection_when_pre_selected' => false,
		];
	}

	/**
	 * List of keys of the default fields we want to display on the builder.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function default_fields() {

		return [
			// 'name',
		];
	}

	/**
	 * If you want to force a particular attribute to a value, declare it here.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function force_attributes() {

		return [
			'id'       => 'template_selection',
			'name'     => __('Template Selection', 'ultimate-multisite'),
			'required' => true,
		];
	}

	/**
	 * Returns the list of available pricing table templates.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_template_selection_templates() {

		$available_templates = Field_Templates_Manager::get_instance()->get_templates_as_options('template_selection');

		return $available_templates;
	}

	/**
	 * Returns the list of additional fields specific to this type.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_fields() {

		$editor_fields = [];

		$editor_fields['cols'] = [
			'type' => 'hidden',
		];

		$editor_fields['template_selection_type'] = [
			'type'      => 'select',
			'title'     => __('Available templates', 'ultimate-multisite'),
			'desc'      => __('How do you want to choose available which templates will be available.', 'ultimate-multisite'),
			'order'     => 20,
			'options'   => [
				'name'       => __('Select by names', 'ultimate-multisite'),
				'categories' => __('Select by categories', 'ultimate-multisite'),
				'all'        => __('All templates', 'ultimate-multisite'),
			],
			'html_attr' => [
				'v-model' => 'template_selection_type',
			],
		];

		$editor_fields['template_selection_categories'] = [
			'type'              => 'select',
			'title'             => __('Template Categories', 'ultimate-multisite'),
			'placeholder'       => __('e.g.: Landing Page, Health...', 'ultimate-multisite'),
			'desc'              => __('Customers will be able to filter by categories during signup.', 'ultimate-multisite'),
			'order'             => 21,
			'options'           => Site::get_all_categories(),
			'html_attr'         => [
				'data-selectize-categories' => 1,
				'multiple'                  => 1,
			],
			'wrapper_html_attr' => [
				'v-show' => 'template_selection_type === "categories"',
			],
		];

		$editor_fields['template_selection_sites'] = [
			'type'              => 'model',
			'title'             => __('Template Sites', 'ultimate-multisite'),
			'placeholder'       => __('e.g. Template Site 1, My Agency', 'ultimate-multisite'),
			'desc'              => __('Be sure to add the templates in the order you want them to show up.', 'ultimate-multisite'),
			'order'             => 22,
			'html_attr'         => [
				'v-model'           => 'template_selection_sites',
				'data-model'        => 'site',
				'data-value-field'  => 'blog_id',
				'data-label-field'  => 'title',
				'data-search-field' => 'title',
				'data-max-items'    => 999,
				'data-include'      => implode(
					',',
					wu_get_site_templates(
						[
							'fields' => 'blog_id',
						]
					)
				),
			],
			'wrapper_html_attr' => [
				'v-show' => 'template_selection_type === \'name\'',
			],
		];

		$editor_fields['hide_template_selection_when_pre_selected'] = [
			'type'      => 'toggle',
			'title'     => __('Hide when Pre-Selected', 'ultimate-multisite'),
			'desc'      => __('Prevent customers from seeing this field when a template was already selected via the URL.', 'ultimate-multisite'),
			'tooltip'   => __('If the template selection field is the only field in the current step, the step will be skipped.', 'ultimate-multisite'),
			'value'     => 0,
			'order'     => 23,
			'html_attr' => [
				'v-model' => 'hide_template_selection_when_pre_selected',
			],
		];

		$editor_fields['template_selection_template'] = [
			'type'   => 'group',
			'order'  => 24,
			'desc'   => Field_Templates_Manager::get_instance()->render_preview_block('template_selection'),
			'fields' => [
				'template_selection_template' => [
					'type'            => 'select',
					'title'           => __('Template Selector Template', 'ultimate-multisite'),
					'placeholder'     => __('Select your Template', 'ultimate-multisite'),
					'options'         => [$this, 'get_template_selection_templates'],
					'wrapper_classes' => 'wu-flex-grow',
					'html_attr'       => [
						'v-model' => 'template_selection_template',
					],
				],
			],
		];

		// phpcs:disable
		// @todo: re-add developer notes.
		// $editor_fields['_dev_note_develop_your_own_template_1'] = array(
		// 'type'            => 'note',
		// 'order'           => 99,
		// 'wrapper_classes' => 'sm:wu-p-0 sm:wu-block',
		// 'classes'         => '',
		// 'desc'            => sprintf('<div class="wu-p-4 wu-bg-blue-100 wu-text-grey-600">%s</div>', sprintf(__('Want to add customized template selection templates?<br><a target="_blank" class="wu-no-underline" href="%s">See how you can do that here</a>.', 'ultimate-multisite'), esc_url(wu_get_documentation_url('wp-ultimo-checkout-forms')))),
		// );
		// phpcs:enable

		return $editor_fields;
	}

	/**
	 * Treat the attributes array to avoid reaching the input var limits.
	 *
	 * @since 2.0.0
	 *
	 * @param array $attributes The attributes.
	 * @return array
	 */
	public function reduce_attributes($attributes) {

		$array_sites = json_decode(json_encode($attributes['sites']), true); // phpcs:ignore

		$attributes['sites'] = array_values(array_column($array_sites, 'blog_id'));

		return $attributes;
	}

	/**
	 * Checks whether the customer can pick at least one of the given templates.
	 *
	 * Applies the same product-based filtering as the rendered template cards
	 * (wu_template_selection_render_attributes) for the products currently in
	 * the checkout, so plans that assign a template, or that allow none of the
	 * listed templates, do not require a choice the customer cannot make.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Site[] $sites          The active sites listed by the field.
	 * @param int[]                    $customer_sites IDs of the customer's own sites offered as templates.
	 * @return bool
	 */
	protected function has_selectable_templates($sites, $customer_sites = []) {

		$site_ids = array_values(array_map(fn($site) => $site->get_id(), $sites));

		if ( ! self::has_card_sites($site_ids, $customer_sites)) {
			return false;
		}

		$products = array_filter((array) \WP_Ultimo\Checkout\Checkout::get_instance()->request_or_session('products', []));

		if (empty($products)) {
			return true;
		}

		$filtered = apply_filters(
			'wu_template_selection_render_attributes',
			[
				'products'       => array_values($products),
				'sites'          => $site_ids,
				'customer_sites' => $customer_sites,
			]
		);

		if (isset($filtered['should_display']) && ! $filtered['should_display']) {
			return false;
		}

		return self::has_card_sites((array) wu_get_isset($filtered, 'sites', []), $customer_sites);
	}

	/**
	 * Checks whether any of the given sites is rendered as a template card.
	 *
	 * Mirrors the template selection views, which only show sites of the
	 * site_template type and the customer's own sites.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $site_ids       Site IDs to check.
	 * @param array $customer_sites IDs of the customer's own sites offered as templates.
	 * @return bool
	 */
	public static function has_card_sites($site_ids, $customer_sites = []) {

		$customer_sites = array_map('intval', (array) $customer_sites);

		foreach ((array) $site_ids as $site_id) {
			$site = wu_get_site((int) $site_id);

			if ( ! $site || ! $site->is_active()) {
				continue;
			}

			if ('site_template' === $site->get_type() || in_array($site->get_id(), $customer_sites, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the field/element actual field array to be used on the checkout form.
	 *
	 * @since 2.0.0
	 *
	 * @param array $attributes Attributes saved on the editor form.
	 * @return array An array of fields, not the field itself.
	 */
	public function to_fields_array($attributes) {

		$checkout_fields = [];

		/*
		 * The hidden template_id input carries the customer's choice. It is
		 * flagged as required so the checkout validation (server and client)
		 * rejects a step submission when no template was chosen. The `id` key
		 * lets Checkout::get_validation_rules() match it to the template_id rule.
		 */
		$checkout_fields['template_id'] = [
			'id'        => 'template_id',
			'type'      => 'hidden',
			'required'  => (bool) wu_get_isset($attributes, 'required', true),
			'html_attr' => [
				'v-model' => 'template_id',
			],
		];

		/**
		 * Hide when pre-selected.
		 *
		 * The customer has no selector to correct an empty choice here (for
		 * example a link to a deleted template), so do not require one. A valid
		 * pre-selection still submits its template_id.
		 */
		if (wu_should_hide_form_field($attributes)) {
			$checkout_fields['template_id']['required'] = false;

			return $checkout_fields;
		}

		if (wu_get_isset($attributes, 'template_selection_template') === 'legacy') {
			wp_register_script('wu-legacy-signup', wu_get_asset('legacy-signup.js', 'js'), ['wu-functions'], wu_get_version(), true);

			wp_enqueue_script('wu-legacy-signup');

			wp_enqueue_style('legacy-shortcodes', wu_get_asset('legacy-shortcodes.css', 'css'), ['dashicons'], wu_get_version());
		}

		$site_list = $this->site_list($attributes);

		$customer_sites = [];

		if (wu_get_setting('allow_own_site_as_template', false)) {
			$customer = wu_get_current_customer();

			if ($customer) {
				$customer_sites = $customer->get_sites(['fields' => 'ids']);

				$site_list = array_merge(
					$customer_sites,
					$site_list
				);
			}
		}

		$sites = array_map('wu_get_site', $site_list);

		$sites = array_filter($sites);

		// Remove inactive sites
		$sites = array_filter($sites, fn($site) => $site->is_active());

		/*
		 * Nothing to choose from: do not block the signup on an empty list.
		 * This uses the same product filtering as the rendered cards, so a plan
		 * that assigns a template or allows none of the listed ones is exempt.
		 */
		if ( ! $this->has_selectable_templates($sites, $customer_sites)) {
			$checkout_fields['template_id']['required'] = false;
		}

		$template_attributes = [
			'sites'          => $sites,
			'name'           => $attributes['name'],
			'cols'           => $attributes['cols'],
			'categories'     => $attributes['template_selection_categories'] ?? \WP_Ultimo\Models\Site::get_all_categories($sites),
			'customer_sites' => $customer_sites,
		];

		$template_class = Field_Templates_Manager::get_instance()->get_template_class('template_selection', $attributes['template_selection_template']);

		$desc = function () use ($template_attributes, $template_class) {
			if ($template_class) {
				$template_class->render_container($template_attributes, $this);
			} else {
				esc_html_e('Template does not exist.', 'ultimate-multisite');
			}
		};

		$checkout_fields[ $attributes['id'] ] = [
			'type'            => 'note',
			'desc'            => $desc,
			'wrapper_classes' => $attributes['element_classes'],
		];

		return $checkout_fields;
	}

	/**
	 * Return site list according to selection type used.
	 *
	 * @param  array $attributes Attributes saved on the editor form.
	 * @return array             Array of template ID's
	 */
	protected function site_list(array $attributes): array {

		$selection_type = wu_get_isset($attributes, 'template_selection_type', 'name');

		if ('name' === $selection_type) {
			return explode(',', $attributes['template_selection_sites']);
		}

		if ('all' === $selection_type) {
			return wu_get_site_templates(['fields' => 'blog_id']);
		}

		if ('categories' === $selection_type) {
			return array_column(
				\WP_Ultimo\Models\Site::get_all_by_categories(
					$attributes['template_selection_categories'],
					[
						'fields' => ['blog_id'],
					],
				),
				'blog_id'
			);
		}

		return explode(',', $attributes['template_selection_sites']);
	}
}
