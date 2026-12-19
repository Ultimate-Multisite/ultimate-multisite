<?php
/**
 * Wraps the validation library being used by Ultimate Multisite.
 *
 * @package WP_Ultimo
 * @subpackage Helper
 * @since 2.0.0
 */

namespace WP_Ultimo\Helpers;

use Rakit\Validation\Validator as Validator_Helper;
use WP_Ultimo\Helpers\Validation_Rules\Unique;
use WP_Ultimo\Helpers\Validation_Rules\Unique_Site;
use WP_Ultimo\Helpers\Validation_Rules\Exists;
use WP_Ultimo\Helpers\Validation_Rules\Checkout_Steps;
use WP_Ultimo\Helpers\Validation_Rules\Price_Variations;
use WP_Ultimo\Helpers\Validation_Rules\Domain;
use WP_Ultimo\Helpers\Validation_Rules\Site_Template;
use WP_Ultimo\Helpers\Validation_Rules\Products;
use WP_Ultimo\Helpers\Validation_Rules\Country;
use WP_Ultimo\Helpers\Validation_Rules\State;
use WP_Ultimo\Helpers\Validation_Rules\City;
use WP_Ultimo\Helpers\Validation_Rules\Unique_Customer_Email;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Wraps the validation library being used by Ultimate Multisite.
 *
 * @since 2.0.0
 */
class Validator {

	/**
	 * Holds an instance of the validator object.
	 *
	 * @since 2.0.0
	 * @var \Rakit\Validation\Validator
	 */
	protected $validator;

	/**
	 * Holds an instance of the validation being performed.
	 *
	 * @since 2.0.0
	 * @var \Rakit\Validation\Validation
	 */
	protected $validation;

	/**
	 * Holds the errors returned from validation.
	 *
	 * @since 2.0.0
	 * @var \WP_Error
	 */
	protected $errors;

	/**
	 * Sets up the validation library and makes the error messages translatable.
	 *
	 * @since 2.0.0
	 */
	public function __construct() {

		// translators: %s is the field name.
		$field_required_message = sprintf(__('The %s field is required', 'ultimate-multisite'), ':attribute');

		$template_required_message = __('Please choose a template.', 'ultimate-multisite');

		$validation_error_messages = apply_filters(
			'wu_validator_error_messages',
			[
				'required'             => $field_required_message,
				'required_without'     => $field_required_message,
				'required_with'        => $field_required_message,
				// translators: %s is the email field identifier
				'email'                => sprintf(__('The %s is not a valid email', 'ultimate-multisite'), ':attribute'),
				// translators: 1st %s is the field name; 2nd is the allowed value
				'min'                  => sprintf(__('The %1$s minimum is %2$s', 'ultimate-multisite'), ':attribute', ':min'),
				// translators: 1st %s is the field name; 2nd is the allowed value
				'max'                  => sprintf(__('The %1$s maximum is %2$s', 'ultimate-multisite'), ':attribute', ':max'),
				// translators: %s is the field identifier
				'alpha_dash'           => sprintf(__('The %s only allows a-z, 0-9, _ and -', 'ultimate-multisite'), ':attribute'),
				// translators: %s is the field identifier
				'lowercase'            => sprintf(__('The %s must be lowercase', 'ultimate-multisite'), ':attribute'),
				// translators: %s is the field identifier
				'integer'              => sprintf(__('The %s must be an integer', 'ultimate-multisite'), ':attribute'),
				// translators: %1Password confirmation$s is the field name; %2$s is the 2nd field name.
				'same'                 => sprintf(__('Oops! Your %1$s and %2$s don’t match.', 'ultimate-multisite'), ':attribute', ':field'),
				// Attribute-specific messages ("attribute:rule") take precedence over the generic ones.
				'template_id:required' => $template_required_message,
				'template_id:min'      => $template_required_message,
			],
			$this
		);

		$this->validator = new Validator_Helper($validation_error_messages);

		$this->validator->setTranslations(
			[
				'and' => __('and', 'ultimate-multisite'),
				'or'  => __('or', 'ultimate-multisite'),
			]
		);

		$this->validator->addValidator('unique', new Unique());
		$this->validator->addValidator('unique_site', new Unique_Site());
		$this->validator->addValidator('exists', new Exists());
		$this->validator->addValidator('checkout_steps', new Checkout_Steps());
		$this->validator->addValidator('price_variations', new Price_Variations());
		$this->validator->addValidator('domain', new Domain());
		$this->validator->addValidator('site_template', new Site_Template());
		$this->validator->addValidator('products', new Products());
		$this->validator->addValidator('country', new Country());
		$this->validator->addValidator('state', new State());
		$this->validator->addValidator('city', new City());
		$this->validator->addValidator('unique_customer_email', new Unique_Customer_Email());
	}

	/**
	 * Validates the data passed according to the rules passed.
	 *
	 * @since 2.0.0
	 * @link https://github.com/rakit/validation#available-rules
	 *
	 * @param array $data Data to be validated.
	 * @param array $rules List of rules to validate against.
	 * @param array $aliases List of aliases to be used with the validator.
	 * @return \WP_Ultimo\Helpers\Validator
	 */
	public function validate($data, $rules = [], $aliases = []) {

		$this->errors = new \WP_Error();

		$this->validation = $this->validator->make($data, $rules);

		$this->validation->setAliases($aliases);

		$this->validation->validate();

		return $this;
	}

	/**
	 * Returns true when the validation fails.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function fails() {

		return $this->validation->fails();
	}

	/**
	 * Returns a WP_Error object containing all validation errors.
	 *
	 * @since 2.0.0
	 * @return \WP_Error
	 */
	public function get_errors() {

		$errors = $this->validation->errors()->toArray();

		$this->cast_to_wp_error($errors);

		return $this->errors;
	}

	/**
	 * Converts the native error structure to a WP_Error object.
	 *
	 * @since 2.0.0
	 *
	 * @param array $errors Array containing the errors returned.
	 * @return void
	 */
	protected function cast_to_wp_error($errors) {

		foreach ($errors as $key => $error_messages) {
			foreach ($error_messages as $error_message) {
				$this->errors->add($key, $error_message);
			}
		}
	}

	/**
	 * Get holds an instance of the validation being performed.
	 *
	 * @since 2.0.0
	 * @return \Rakit\Validation\Validation
	 */
	public function get_validation() {

		return $this->validation;
	}
}
