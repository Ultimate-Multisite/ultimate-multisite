<?php
/**
 * System info table view.
 *
 * @since 2.0.0
 */
defined('ABSPATH') || exit;

// Values may be translated, so match both the English and the localized strings.
$wu_positive_values = array_unique(['Yes', 'Enabled', __('Yes', 'ultimate-multisite'), __('Enabled', 'ultimate-multisite')]);
$wu_negative_values = array_unique(['No', 'Disabled', __('No', 'ultimate-multisite'), __('Disabled', 'ultimate-multisite')]);

?>
<table class='wu-table-auto striped wu-w-full'>

	<?php if (empty($data)) : ?>

		<tr>
			<td colspan="2" class="wu-px-4 wu-py-2">
				<?php esc_html_e('No items found.', 'ultimate-multisite'); ?>
			</td>
		</tr>

	<?php endif; ?>

	<?php foreach ($data as $key => $value) : ?>

		<tr>

				<td class='wu-px-4 wu-py-2 wu-w-4/12'> <?php echo esc_html($value['title']); ?> </td>

				<td class='wu-px-4 wu-py-2 wu-text-center wu-w-5'>

					<?php wu_tooltip($value['tooltip']); ?>

				</td>

				<?php if ( ! empty($value['is_status']) && in_array($value['value'], $wu_positive_values, true)) : ?>

					<td class='wu-px-4 wu-py-2'>
						<span class="dashicons dashicons-yes wu-text-green-400" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php echo esc_html($value['value']); ?></span>
					</td>

				<?php elseif ( ! empty($value['is_status']) && in_array($value['value'], $wu_negative_values, true)) : ?>

					<td class='wu-px-4 wu-py-2'>
						<span class="dashicons dashicons-no-alt wu-text-red-600" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php echo esc_html($value['value']); ?></span>
					</td>

				<?php else : ?>

					<td class='wu-px-4 wu-py-2'> <?php echo esc_html($value['value']); ?> </td>

				<?php endif; ?>

		</tr>

	<?php endforeach; ?>

</table>
