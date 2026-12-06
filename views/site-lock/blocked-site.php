<?php
/**
 * Blocked Site element: explains why a site is blocked on the main site block pages.
 *
 * @package WP_Ultimo
 * @subpackage Views
 * @since n.e.x.t
 *
 * @var array  $atts      Element attributes: title, visitor_message, show_login_link.
 * @var array  $context   The lock context of the blocked site, see Site_Manager::get_backend_lock_context(). Empty when no site was passed.
 * @var string $login_url Login URL that comes back to this page.
 */

defined('ABSPATH') || exit;

$is_owner  = ! empty($context['is_owner']);
$is_locked = $context && 'none' !== $context['reason'];

if ($is_owner && $is_locked) {
	$heading = __('Your site is paused', 'ultimate-multisite');
	$message = \WP_Ultimo\Managers\Site_Manager::get_instance()->get_backend_lock_message($context['reason'], $context);
} elseif ($is_owner) {
	$heading = __('Your site is available', 'ultimate-multisite');
	// translators: %s: site title.
	$message = sprintf(__('%s is not blocked anymore.', 'ultimate-multisite'), '<strong>' . esc_html($context['site_title']) . '</strong>');
} else {
	$heading = $atts['title'];
	$message = $atts['visitor_message'];
}

$show_login_link = ! is_user_logged_in() && ! empty($atts['show_login_link']);

?>
<div class="wu-styling wu-blocked-site">

	<div class="wu-p-4 wu-border wu-border-solid wu-border-gray-300 wu-rounded wu-bg-white">

		<?php if ($heading) : ?>
			<h2 class="wu-m-0 wu-mb-2 wu-text-xl wu-font-semibold"><?php echo esc_html($heading); ?></h2>
		<?php endif; ?>

		<p class="wu-m-0 wu-text-base wu-text-gray-700"><?php echo wp_kses_post($message); ?></p>

		<?php if ($is_owner && $is_locked && ($context['renew_url'] || $context['account_url'])) : ?>

			<p class="wu-flex wu-flex-wrap wu-gap-2 wu-m-0 wu-mt-4">

				<?php if ($context['renew_modal_url']) : ?>
					<a class="wubox wu-blocked-site-button wu-inline-block wu-px-4 wu-py-2 wu-rounded wu-bg-blue-500 wu-text-white wu-font-medium wu-no-underline" title="<?php echo esc_attr($context['renew_label']); ?>" href="<?php echo esc_url($context['renew_modal_url']); ?>"><?php echo esc_html($context['renew_label']); ?></a>
				<?php elseif ($context['renew_url']) : ?>
					<a class="wu-blocked-site-button wu-inline-block wu-px-4 wu-py-2 wu-rounded wu-bg-blue-500 wu-text-white wu-font-medium wu-no-underline" href="<?php echo esc_url($context['renew_url']); ?>"><?php echo esc_html($context['renew_label']); ?></a>
				<?php endif; ?>

				<?php if ($context['account_url']) : ?>
					<a class="wu-blocked-site-button wu-inline-block wu-px-4 wu-py-2 wu-rounded wu-border wu-border-solid wu-border-blue-500 wu-bg-white wu-text-blue-600 wu-font-medium wu-no-underline" href="<?php echo esc_url($context['account_url']); ?>"><?php esc_html_e('Go to your Account page', 'ultimate-multisite'); ?></a>
				<?php endif; ?>

			</p>

		<?php elseif ($is_owner && $context['site_url']) : ?>

			<p class="wu-m-0 wu-mt-4">
				<a class="wu-blocked-site-button wu-inline-block wu-px-4 wu-py-2 wu-rounded wu-border wu-border-solid wu-border-blue-500 wu-bg-white wu-text-blue-600 wu-font-medium wu-no-underline" href="<?php echo esc_url($context['site_url']); ?>"><?php esc_html_e('Visit your site', 'ultimate-multisite'); ?></a>
			</p>

		<?php elseif ($show_login_link) : ?>

			<p class="wu-m-0 wu-mt-4 wu-text-sm">
				<?php
				// translators: %s: login URL.
				echo wp_kses_post(sprintf(__('Do you own this site? <a href="%s">Log in</a> to renew it.', 'ultimate-multisite'), esc_url($login_url)));
				?>
			</p>

		<?php endif; ?>

	</div>

</div>
