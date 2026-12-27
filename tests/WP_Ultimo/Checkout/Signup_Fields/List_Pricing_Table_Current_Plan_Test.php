<?php

namespace WP_Ultimo\Checkout\Signup_Fields;

/**
 * Tests the current plan mark of the list pricing table.
 */
class List_Pricing_Table_Current_Plan_Test extends \WP_UnitTestCase {

	/**
	 * The checkout renders the plans in a separate request: only the attributes tell the current plan.
	 */
	public function test_marks_only_the_current_plan(): void {
		$plans = [];

		foreach (['pro', 'basic'] as $slug) {
			$plans[] = wu_create_product(
				[
					'name'          => $slug,
					'slug'          => "mark-$slug",
					'type'          => 'plan',
					'pricing_type'  => 'paid',
					'amount'        => 10,
					'currency'      => 'USD',
					'recurring'     => true,
					'duration'      => 1,
					'duration_unit' => 'month',
					'active'        => true,
				]
			)->get_id();
		}

		$template   = new Field_Templates\Pricing_Table\List_Pricing_Table_Field_Template();
		$attributes = [
			'products'                  => array_map(fn($id) => ['id' => $id], $plans),
			'name'                      => 'Plans',
			'force_different_durations' => false,
			'classes'                   => '',
			'duration'                  => 1,
			'duration_unit'             => 'month',
		];

		$this->assertStringNotContainsString('wu-current-plan', $template->render($attributes));

		$html = $template->render($attributes + ['current_plan_id' => (string) $plans[0]]);

		$this->assertSame(1, substr_count($html, 'wu-current-plan'));
		$this->assertLessThan(strpos($html, 'wu-product-' . $plans[1]), strpos($html, 'wu-current-plan'));
	}
}
