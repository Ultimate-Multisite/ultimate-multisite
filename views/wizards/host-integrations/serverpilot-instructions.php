<?php
/**
 * ServerPilot instructions view.
 *
 * @since 2.1.2
 */
defined('ABSPATH') || exit;
?>
<article id="fullArticle">
	<h1 id="step-1-getting-a-serverpilot-api-key" class="intercom-align-left" data-post-processed="true"><?php esc_html_e('Step 1: Getting the API Key and the Client ID', 'ultimate-multisite'); ?></h1>
	<p class="intercom-align-left"><?php esc_html_e('In Your ServerPilot admin panel, first go to the Account Settings page and navigate to the API link, there you can get the API Key and Client ID (if the API Key field is empty, click the New API Key button).', 'ultimate-multisite'); ?> <b><?php esc_html_e('Paste those values somewhere as we\'ll need them in a later step.', 'ultimate-multisite'); ?></b></p>
	<div class="intercom-container intercom-align-left">
		<img class="wu-w-full" src="<?php echo esc_url(wu_get_asset('serverpilot-1.webp', 'img/hosts')); ?>">
	</div>

	<h1 id="step-2-get-the-server-id" class="intercom-align-left" data-post-processed="true"><?php esc_html_e('Step 2: Getting the App ID', 'ultimate-multisite'); ?></h1>
	<p class="intercom-align-left"><?php esc_html_e('Next, we’ll need to get the App ID for your WordPress site. To find that ID, navigate to your app’s manage page:', 'ultimate-multisite'); ?></p>
	<div class="intercom-container intercom-align-left">
		<img class="wu-w-full" src="<?php echo esc_url(wu_get_asset('serverpilot-2.webp', 'img/hosts')); ?>">
	</div>
	<p class="intercom-align-left"><?php esc_html_e('Then, take a look at the URL at the top of your browser. The APP ID is the portion between the app/ and the /settings segments of the URL.', 'ultimate-multisite'); ?></p>

	<div class="intercom-container intercom-align-left">
		<img class="wu-w-full" src="<?php echo esc_url(wu_get_asset('serverpilot-3.webp', 'img/hosts')); ?>">
	</div>

	<p class="intercom-align-left"><?php esc_html_e('After this you can proceed to the next integration step where you can paste these values in the related fields.', 'ultimate-multisite'); ?></p>

</article>
