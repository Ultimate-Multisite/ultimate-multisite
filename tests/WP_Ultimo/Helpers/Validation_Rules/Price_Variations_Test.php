<?php

namespace WP_Ultimo\Helpers\Validation_Rules;

use WP_UnitTestCase;

class Price_Variations_Test extends WP_UnitTestCase {

	private function make_rule($duration, $unit) {

		$rule = new Price_Variations();

		$rule->fillParameters([$duration, $unit]);

		return $rule;
	}

	public function test_same_duration_and_unit_is_rejected() {

		$rule = $this->make_rule(1, 'month');

		$this->assertFalse($rule->check([
			[
				'duration'      => '1',
				'duration_unit' => 'month',
				'amount'        => 10,
			],
		]));
	}

	public function test_fractional_duration_is_not_treated_as_equal_to_whole_duration() {

		$rule = $this->make_rule(1, 'month');

		$this->assertTrue($rule->check([
			[
				'duration'      => '1.5',
				'duration_unit' => 'month',
				'amount'        => 10,
			],
		]));
	}

	public function test_same_duration_with_different_unit_is_accepted() {

		$rule = $this->make_rule(1, 'month');

		$this->assertTrue($rule->check([
			[
				'duration'      => '1',
				'duration_unit' => 'year',
				'amount'        => 10,
			],
		]));
	}
}
