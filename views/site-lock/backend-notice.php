<?php
/**
 * Banner shown on the admin pages that stay open on a paused dashboard.
 *
 * @package WP_Ultimo
 * @subpackage Views
 * @since n.e.x.t
 *
 * @var array  $args        The lock context, see Site_Manager::get_backend_lock_context().
 * @var string $title       The banner title.
 * @var string $renew_url   URL to renew or upgrade the membership. Empty when unavailable.
 * @var string $renew_modal_url URL of the resubscribe modal, which preselects the previous plan. Empty when unavailable.
 * @var string $renew_label Label of the renew button.
 * @var string $reason      The lock reason.
 */

defined('ABSPATH') || exit;

$message = \WP_Ultimo\Managers\Site_Manager::get_instance()->get_backend_lock_message($reason, $args);

$show_renew_button = $renew_url && 'wu-checkout' !== wu_request('page');

?>
<div class="notice notice-warning wu-admin-notice wu-backend-lock-notice" role="alert">
	<p><strong><?php echo esc_html($title); ?></strong></p>
	<p><?php echo wp_kses_post($message); ?></p>
	<?php if ($show_renew_button) : ?>
		<p>
			<?php if ($renew_modal_url) : ?>
				<a class="button button-primary wubox" title="<?php echo esc_attr($renew_label); ?>" href="<?php echo esc_url($renew_modal_url); ?>"><?php echo esc_html($renew_label); ?></a>
			<?php else : ?>
				<a class="button button-primary" href="<?php echo esc_url($renew_url); ?>"><?php echo esc_html($renew_label); ?></a>
			<?php endif; ?>
		</p>
	<?php endif; ?>
</div>
