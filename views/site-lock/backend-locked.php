<?php
/**
 * Page shown when a site dashboard is paused by the backend lock.
 *
 * @package WP_Ultimo
 * @subpackage Views
 * @since n.e.x.t
 *
 * @var array  $args         The lock context, see Site_Manager::get_backend_lock_context().
 * @var string $title        The page title.
 * @var bool   $is_owner     Whether the current user owns the site membership.
 * @var string $renew_url    URL to renew or upgrade the membership. Empty when unavailable.
 * @var string $renew_label  Label of the renew button.
 * @var string $account_url  URL of the site Account page. Empty for other users.
 * @var string $owner_name   Display name of the site owner.
 * @var string $owner_email  Email address of the site owner.
 * @var string $home_url     URL of the main site.
 * @var string $network_name Name of the network.
 * @var string $logout_url   Logout URL.
 * @var string $reason       The lock reason.
 */

defined('ABSPATH') || exit;

$message = \WP_Ultimo\Managers\Site_Manager::get_instance()->get_backend_lock_message($reason, $args);

/*
 * This page has no wubox, so it cannot open the resubscribe modal that
 * preselects the previous plan. For a lapsed membership, the Renew button
 * goes to the Account page, where Renew opens that modal. The direct link
 * stays for upgrades (sites above the plan quota).
 */
$renew_modal_url = $args['renew_modal_url'] ?? '';
$primary_url     = $renew_modal_url && $account_url ? $account_url : $renew_url;
$show_account    = $account_url && $primary_url !== $account_url;

?>
<style>
	.wu-backend-lock h1 { margin: 0 0 12px; padding: 0; border: 0; font-size: 22px; line-height: 1.3; color: #1d2327; }
	.wu-backend-lock p { font-size: 15px; line-height: 1.6; }
	.wu-backend-lock-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 20px 0 4px; }
	.wu-backend-lock-actions .button { margin: 0; }
	.wu-backend-lock-actions .button-primary { background: #2271b1; border-color: #2271b1; color: #fff; }
	.wu-backend-lock-actions .button-primary:hover, .wu-backend-lock-actions .button-primary:focus { background: #135e96; border-color: #135e96; color: #fff; }
	.wu-backend-lock-owner { padding: 12px 14px; background: #f6f7f7; border-radius: 4px; }
	.wu-backend-lock-footer { margin-top: 24px; padding-top: 12px; border-top: 1px solid #dcdcde; font-size: 13px; color: #646970; }
	.wu-backend-lock-footer a { margin-right: 16px; }
</style>
<div class="wu-backend-lock">

	<h1><?php echo esc_html($title); ?></h1>

	<p><?php echo wp_kses_post($message); ?></p>

	<?php if ($is_owner && ($primary_url || $account_url)) : ?>

		<div class="wu-backend-lock-actions">

			<?php if ($primary_url) : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url($primary_url); ?>"><?php echo esc_html($renew_label); ?></a>
			<?php endif; ?>

			<?php if ($show_account) : ?>
				<a class="button button-large" href="<?php echo esc_url($account_url); ?>"><?php esc_html_e('Go to your Account page', 'ultimate-multisite'); ?></a>
			<?php endif; ?>

		</div>

	<?php elseif ( ! $is_owner && $owner_name) : ?>

		<p class="wu-backend-lock-owner">
			<?php esc_html_e('Site owner:', 'ultimate-multisite'); ?>
			<strong><?php echo esc_html($owner_name); ?></strong>
			<?php if ($owner_email) : ?>
				&mdash; <a href="<?php echo esc_url('mailto:' . $owner_email); ?>"><?php echo esc_html($owner_email); ?></a>
			<?php endif; ?>
		</p>

	<?php endif; ?>

	<p class="wu-backend-lock-footer">
		<a href="<?php echo esc_url($home_url); ?>">
			<?php
			// translators: %s: network name.
			echo esc_html($network_name ? sprintf(__('Go to %s', 'ultimate-multisite'), $network_name) : __('Go to the main site', 'ultimate-multisite'));
			?>
		</a>
		<a href="<?php echo esc_url($logout_url); ?>"><?php esc_html_e('Log out', 'ultimate-multisite'); ?></a>
	</p>

</div>
