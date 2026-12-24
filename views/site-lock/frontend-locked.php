<?php
/**
 * Page shown to visitors when a site is blocked.
 *
 * @package WP_Ultimo
 * @subpackage Views
 * @since n.e.x.t
 *
 * @var string $site_title The site title.
 */

defined('ABSPATH') || exit;

?>
<style>
	body#error-page { margin-top: 14vh; padding: 40px 32px; border: 0; border-radius: 12px; box-shadow: 0 8px 30px rgba(0, 0, 0, .08); max-width: 520px; text-align: center; }
	.wu-frontend-lock-icon { width: 56px; height: 56px; color: #646970; }
	.wu-frontend-lock-site { margin: 12px 0 0; font-size: 15px; color: #646970; }
	.wu-frontend-lock h1 { margin: 4px 0 12px; padding: 0; border: 0; font-size: 24px; line-height: 1.35; color: #1d2327; }
	.wu-frontend-lock p { font-size: 16px; line-height: 1.7; }
	.wu-frontend-lock small { display: inline-block; margin-top: 16px; font-size: 14px; color: #646970; }
</style>
<div class="wu-frontend-lock">

	<svg class="wu-frontend-lock-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/></svg>

	<?php if ($site_title) : ?>
		<p class="wu-frontend-lock-site"><?php echo esc_html($site_title); ?></p>
	<?php endif; ?>

	<h1><?php esc_html_e('Site not available', 'ultimate-multisite'); ?></h1>

	<p>
		<?php
		// translators: %s: link to the login page
		echo wp_kses_post(sprintf(__('This site is not available at the moment.<br><small>If you are the site admin, click <a href="%s">here</a> to login.</small>', 'ultimate-multisite'), esc_url(wp_login_url())));
		?>
	</p>

</div>
