<?php
/**
 * Transactional senders view.
 *
 * @since n.e.x.t
 *
 * @var string $className         The widget wrapper class.
 * @var string $title             The widget title.
 * @var array  $senders           The site's sender records.
 * @var string $effective_default The address currently used as the default sender.
 * @var int    $limit             The maximum number of senders.
 * @var array  $modal             The add sender modal settings.
 */
defined('ABSPATH') || exit;

$status_labels = [
	'requested'    => [__('Requested', 'ultimate-multisite'), 'wu-bg-gray-200 wu-text-gray-700'],
	'provisioning' => [__('Setting up', 'ultimate-multisite'), 'wu-bg-yellow-200 wu-text-yellow-700'],
	'pending_dns'  => [__('Waiting for DNS', 'ultimate-multisite'), 'wu-bg-yellow-200 wu-text-yellow-700'],
	'verified'     => [__('Verified', 'ultimate-multisite'), 'wu-bg-green-200 wu-text-green-700'],
	'refused'      => [__('Refused', 'ultimate-multisite'), 'wu-bg-red-200 wu-text-red-700'],
];

$can_add = count($senders) < $limit;

?>
<div class="wu-styling <?php echo esc_attr($className); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase ?>">

	<div class="<?php echo esc_attr(wu_env_picker('', 'wu-widget-inset')); ?>">

	<div class="wu-p-4 wu-flex wu-items-center <?php echo esc_attr(wu_env_picker('', 'wu-bg-gray-100')); ?>">

		<?php if ($title) : ?>

		<h3 class="wu-m-0 <?php echo esc_attr(wu_env_picker('', 'wu-widget-title')); ?>">

			<?php echo esc_html($title); ?>

		</h3>

		<?php endif; ?>

		<?php if ($can_add) : ?>

		<div class="wu-ml-auto">

			<a title="<?php echo esc_attr($modal['label']); ?>" href="<?php echo esc_url($modal['url']); ?>" class="wu-text-sm wu-no-underline <?php echo esc_attr($modal['classes']); ?> button">

				<?php echo esc_html($modal['label']); ?>

			</a>

		</div>

		<?php endif; ?>

	</div>

	<div class="wu-border-t wu-border-solid wu-border-0 wu-border-gray-200">

		<table class="wu-m-0 wu-my-2 wu-p-0 wu-w-full">

		<tbody class="wu-align-baseline">

			<?php if ($senders) : ?>

				<?php
				foreach ($senders as $sender) :
					$label = $status_labels[ $sender['status'] ] ?? [$sender['status'], 'wu-bg-gray-200 wu-text-gray-700'];

					$status = sprintf(
						'<span class="wu-py-1 wu-px-2 wu-rounded-sm wu-text-xs wu-leading-none wu-font-mono %s">%s</span>',
						esc_attr($label[1]),
						esc_html($label[0])
					);

					$is_default = strtolower($sender['address']) === strtolower($effective_default)
						|| ('' === $effective_default && ! empty($sender['default']));

					$first_row = [
						'default' => [
							'wrapper_classes' => $is_default ? 'wu-text-blue-600' : '',
							'icon'            => 'dashicons-wu-filter_1 wu-align-text-bottom wu-mr-1',
							'label'           => '',
							'value'           => $is_default ? __('Default', 'ultimate-multisite') : __('Alternate', 'ultimate-multisite'),
						],
					];

					if ( ! empty($sender['last_error'])) {
						// Raw provider errors can expose infrastructure details; only network admins see them.
						$error_message = current_user_can('manage_network')
							? (string) $sender['last_error']
							: __('Setup is not complete yet. It will be retried automatically.', 'ultimate-multisite');

						$first_row['error'] = [
							'wrapper_classes' => 'wu-text-red-500',
							'icon'            => 'dashicons-wu-alert-triangle wu-align-text-bottom wu-mr-1',
							'label'           => '',
							// A closure prevents the row template from treating the string as a callable.
							'value'           => function () use ($error_message) {
								echo esc_html($error_message);
							},
						];
					}

					$second_row_actions = [];

					if ( ! $is_default && ! in_array($sender['status'], ['refused'], true)) {
						$second_row_actions['make_default'] = [
							'wrapper_classes' => 'wubox',
							'icon'            => 'dashicons-wu-edit1 wu-align-middle wu-mr-1',
							'label'           => '',
							'url'             => $sender['default_link'],
							'value'           => __('Make Default', 'ultimate-multisite'),
						];
					}

					$second_row_actions['remove'] = [
						'wrapper_classes' => 'wu-text-red-500 wubox',
						'icon'            => 'dashicons-wu-trash-2 wu-align-middle wu-mr-1',
						'label'           => '',
						'value'           => __('Remove', 'ultimate-multisite'),
						'url'             => $sender['remove_link'],
					];

					?>

					<tr>

					<td class="wu-px-1">

						<?php

						wu_responsive_table_row(
							[
								'id'     => false,
								'title'  => $sender['address'],
								'url'    => false,
								'status' => $status,
							],
							$first_row,
							$second_row_actions
						);

						?>

					</td>

					</tr>

				<?php endforeach; ?>

			<?php else : ?>

			<tr>
				<td>
					<div class="wu-text-center wu-bg-gray-100 wu-rounded wu-uppercase wu-font-semibold wu-text-xs wu-text-gray-700 wu-p-4 wu-m-4 wu-mt-6">
						<span><?php echo esc_html__('No senders added.', 'ultimate-multisite'); ?></span>
					</div>
				</td>
			</tr>

			<?php endif; ?>

		</tbody>

	</table>

	</div>

	</div>

</div>
