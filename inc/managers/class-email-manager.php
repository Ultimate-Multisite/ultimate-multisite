<?php
/**
 * Email Manager
 *
 * Handles processes related to Emails.
 *
 * @package WP_Ultimo
 * @subpackage Managers/Email_Manager
 * @since 2.0.0
 */

namespace WP_Ultimo\Managers;

use Psr\Log\LogLevel;
use WP_Error;
use WP_Ultimo\Managers\Base_Manager;
use WP_Ultimo\Models\Email;
use WP_Ultimo\Helpers\Sender;
use WP_Ultimo\Models\Base_Model;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Handles processes related to emails.
 *
 * @since 2.0.0
 */
class Email_Manager extends Base_Manager {

	use \WP_Ultimo\Apis\Rest_Api;
	use \WP_Ultimo\Apis\WP_CLI;
	use \WP_Ultimo\Traits\Singleton;

	/**
	 * The manager slug.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $slug = 'email';

	/**
	 * The model class associated with this manager.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $model_class = \WP_Ultimo\Models\Email::class;

	/**
	 * All default system emails and their original content.
	 *
	 * @since 2.0.0
	 * @var array
	 */
	protected $registered_default_system_emails = [];

	/**
	 * Payload models that delayed emails store by ID and rebuild when due.
	 *
	 * @since 2.18.0
	 * @var array<string, string> Model name => getter function.
	 */
	const SCHEDULED_PAYLOAD_MODELS = [
		'membership' => 'wu_get_membership',
		'customer'   => 'wu_get_customer',
		'payment'    => 'wu_get_payment',
		'site'       => 'wu_get_site',
		'domain'     => 'wu_get_domain',
		'product'    => 'wu_get_product',
	];

	/**
	 * Largest JSON length Action Scheduler accepts for action arguments.
	 *
	 * @since 2.18.0
	 * @var int
	 */
	const SCHEDULED_ARGS_MAX_LENGTH = 8000;

	/**
	 * Largest invoice PDF, in bytes, that is attached to an email.
	 *
	 * Mail services cap the whole raw message (Amazon SES: 10 MB) and base64
	 * encoding adds about a third to every attachment, so the email is sent
	 * without a bigger PDF instead of the provider rejecting the whole message.
	 * Filter with `wu_invoice_pdf_max_attachment_size`.
	 *
	 * @since 2.19.0
	 * @var int
	 */
	const INVOICE_PDF_MAX_BYTES = 5242880;

	/**
	 * The `phpmailer_init` callbacks that are waiting to attach an invoice.
	 *
	 * @since 2.19.0
	 * @var callable[]
	 */
	protected $pending_invoice_attachments = [];

	/**
	 * Sender captured before WordPress parses the current mail attempt's headers.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	protected $mail_attempt_from = '';

	/**
	 * PHPMailer instance initialized for the current mail attempt.
	 *
	 * @since n.e.x.t
	 * @var object|null
	 */
	protected $mail_attempt_mailer;

	/**
	 * Key in a secondary network's setup state marking its default system emails as created.
	 *
	 * Stored in Table::NETWORK_TABLE_VERSIONS_OPTION, which is already loaded on
	 * every secondary-network request, so the check costs no query.
	 *
	 * @since 2.18.0
	 * @var string
	 */
	const SYSTEM_EMAILS_SETUP_KEY = '_system_emails';

	/**
	 * Instantiate the necessary hooks.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function init(): void {

		$this->enable_rest_api();

		$this->enable_wp_cli();

		/*
		 * Adds the Email fields
		 */
		add_action('wu_settings_emails', [$this, 'add_email_fields']);

		add_action('wu_event', [$this, 'send_system_email'], 10, 2);

		/*
		 * Registering a callback action to a schedule send.
		 */
		add_action('wu_send_schedule_system_email', [$this, 'send_schedule_system_email'], 10, 2);

		/*
		 * Create a log when a mail send fails.
		 */
		add_filter('wp_mail', [$this, 'capture_mail_attempt'], PHP_INT_MAX);
		add_action('phpmailer_init', [$this, 'capture_mailer_for_attempt'], PHP_INT_MAX);
		add_action('wp_mail_failed', [$this, 'log_mailer_failure']);

		add_action('wp_ajax_wu_get_event_payload_placeholders', [$this, 'get_event_placeholders']);

		// Late init: default emails are translated, so text domains must be loaded.
		add_action('init', [$this, 'maybe_create_secondary_network_system_emails'], 99);
	}

	/**
	 * Creates the default system emails after a secondary network's posts table exists.
	 *
	 * A secondary network can finish setup after its tables have been created outside
	 * the regular setup wizard. Creating the defaults here keeps its system emails
	 * available without repeating the idempotent creation check on every request:
	 * once created, the check reads only the network's already-loaded setup state.
	 *
	 * @since 2.18.0
	 * @return void
	 */
	public function maybe_create_secondary_network_system_emails(): void {

		if (is_main_network()) {
			return;
		}

		$network_id = get_current_network_id();
		$state      = \WP_Ultimo\Database\Engine\Table::get_network_setup_state($network_id);

		if ( ! empty($state[ self::SYSTEM_EMAILS_SETUP_KEY ])) {
			return;
		}

		// The posts table records its version in the same state once it is set up; no SHOW TABLES needed.
		$post_table = \WP_Ultimo\Loaders\Table_Loader::get_instance()->post_table;

		if (empty($state[ $post_table->prefixed_name ])) {
			return;
		}

		// Site transients are per network, so a failure here never delays other networks.
		$retry_key = 'wu_system_emails_failed';

		if (get_site_transient($retry_key)) {
			return;
		}

		global $wpdb;

		// One request creates the defaults; others skip instead of duplicating them.
		$lock = \WP_Ultimo\Database\Engine\Table::get_network_setup_lock($network_id);

		if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock, never cached.
			return;
		}

		try {
			// Skips slugs a previous lock holder already created.
			$this->create_all_system_emails();

			foreach (wu_get_default_system_emails() as $email) {
				if (empty($email['slug']) || ! $this->is_created($email['slug'])) {
					// Retry at most hourly instead of rendering every template on each request.
					set_site_transient($retry_key, 1, HOUR_IN_SECONDS);

					return;
				}
			}

			\WP_Ultimo\Database\Engine\Table::set_network_setup_state($network_id, self::SYSTEM_EMAILS_SETUP_KEY, '1');
		} finally {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock, never cached.
		}
	}

	/**
	 * Send the email related to the current event.
	 *
	 * @param string $slug Slug of the event.
	 * @param array  $payload Payload of the event.
	 * @return void.
	 */
	public function send_system_email($slug, $payload): void {

		$all_emails = wu_get_emails(
			[
				'event' => $slug,
			]
		);

		if (empty($all_emails)) {
			$every_email = wu_get_emails();
			if (empty($every_email)) {
				// No system emails registered, probably they weren't created during setup.
				// Let's create them now
				$this->create_all_system_emails();
				$all_emails = wu_get_emails(
					[
						'event' => $slug,
					]
				);
			}
		}

		if (empty($all_emails)) {
			// translators: %s: event slug.
			wu_log_add('mailer', sprintf(__('No emails found for event %s.', 'ultimate-multisite'), $slug));
		}

		/*
		 * Loop through all the emails registered.
		 */
		foreach ($all_emails as $email) {
			if ( ! $email->is_active() || ! $email->applies_to_payload($payload)) {
				continue;
			}

			$when_to_send = $email->get_when_to_send();

			/*
			 * Delayed emails are queued and re-evaluated when they are due,
			 * so content edits, deactivation and plan changes made in the
			 * meantime are respected.
			 */
			if ($when_to_send) {
				$this->schedule_system_email($email, $payload, $when_to_send);

				continue;
			}

			$this->deliver_system_email($email, $payload);
		}
	}

	/**
	 * Queues a delayed system email.
	 *
	 * @since 2.18.0
	 *
	 * @param Email $email        The system email.
	 * @param array $payload      The event payload.
	 * @param int   $when_to_send Timestamp when the email is due.
	 * @return int The scheduled action ID, or 0 on failure.
	 */
	public function schedule_system_email($email, $payload, $when_to_send) {

		$args = [
			'email_id' => (int) $email->get_id(),
			'payload'  => $this->compact_scheduled_payload((array) $payload),
		];

		/*
		 * Action Scheduler rejects arguments longer than 8000 JSON characters
		 * and only logs the failure, so report it against this email.
		 */
		$size = strlen((string) wp_json_encode($args));

		if ($size > self::SCHEDULED_ARGS_MAX_LENGTH) {
			// translators: 1: email slug, 2: size in characters.
			wu_log_add('mailer', sprintf(__('Could not schedule the system email %1$s: its event data is too large (%2$d characters).', 'ultimate-multisite'), $email->get_slug(), $size), LogLevel::ERROR);

			return 0;
		}

		$action_id = (int) wu_schedule_single_action((int) $when_to_send, 'wu_send_schedule_system_email', $args, 'wu_system_emails');

		if ( ! $action_id) {
			// translators: %s: email slug.
			wu_log_add('mailer', sprintf(__('Could not schedule the system email %s.', 'ultimate-multisite'), $email->get_slug()), LogLevel::ERROR);
		}

		return $action_id;
	}

	/**
	 * Replaces model fields in a payload with their IDs for storage.
	 *
	 * Fields of models that still exist are rebuilt by refresh_scheduled_payload()
	 * when the email is due; event-specific fields are kept as captured.
	 *
	 * @since 2.18.0
	 *
	 * @param array $payload The event payload.
	 * @return array
	 */
	protected function compact_scheduled_payload(array $payload): array {

		foreach (self::SCHEDULED_PAYLOAD_MODELS as $model => $getter) {
			$id_key = "{$model}_id";

			if ( ! wu_get_isset($payload, $id_key)) {
				continue;
			}

			$object = call_user_func($getter, $payload[ $id_key ]);

			if ( ! $object) {
				continue;
			}

			$model_keys = array_diff(array_keys(wu_generate_event_payload($model, $object)), [$id_key]);

			$payload = array_diff_key($payload, array_flip($model_keys));
		}

		return $payload;
	}

	/**
	 * Builds a system email subject, optionally prefixed with the network name.
	 *
	 * @since 2.18.0
	 *
	 * @param Email $email   The system email.
	 * @param array $payload The event payload.
	 * @return string The subject before placeholders are replaced.
	 */
	public function get_system_email_subject($email, $payload = []): string {

		$subject = $email->has_subject_prefix()
			? get_network_option(null, 'site_name') . ' - ' . $email->get_title()
			: $email->get_title();

		/**
		 * Filters the subject of a system email before placeholders are replaced.
		 *
		 * @since 2.18.0
		 *
		 * @param string $subject The subject, with the network name prefix if enabled.
		 * @param Email  $email   The system email.
		 * @param array  $payload The event payload.
		 */
		return (string) apply_filters('wu_system_email_subject', $subject, $email, (array) $payload);
	}

	/**
	 * Sends a single system email now.
	 *
	 * @since 2.18.0
	 *
	 * @param Email $email   The system email.
	 * @param array $payload The event payload.
	 * @return bool Whether the mailer accepted the email.
	 */
	public function deliver_system_email($email, $payload): bool {

		if ($email->get_custom_sender()) {
			$from = [
				'name'  => $email->get_custom_sender_name(),
				'email' => $email->get_custom_sender_email(),
			];
		} else {
			$from = [
				'name'  => wu_get_setting('from_name', ''),
				'email' => wu_get_setting('from_email', ''),
			];
		}

		/*
		 * Compiles the target list.
		 */
		$to = $email->get_target_list($payload);

		if (empty($to)) {
			// translators: %s: email slug.
			wu_log_add('mailer', sprintf(__('No targets found for the system email %s.', 'ultimate-multisite'), $email->get_slug()));

			return false;
		}

		$args = [
			'style'   => $email->get_style(),
			'content' => $email->get_content(),
			'subject' => $this->get_system_email_subject($email, $payload),
			'payload' => $payload,
		];

		/*
		 * Add the invoice attachment, if need be.
		 *
		 * The attachment is only meant for the email sent right below, so it
		 * is always detached afterwards. Left registered, it would be added to
		 * every later email sent in the same request or process (for example
		 * a batch of Action Scheduler actions), attaching other customers'
		 * invoices and growing the message until the mail service rejects it.
		 */
		if (wu_get_isset($payload, 'payment_id') && wu_get_setting('attach_invoice_pdf', true) && (! isset($payload['payment_is_paid']) || $payload['payment_is_paid'])) {
			$invoice_payment = wu_get_payment($payload['payment_id']);

			if ($invoice_payment) {
				$file_name = 'invoice-' . $invoice_payment->get_hash() . '.pdf';

				$this->attach_invoice_pdf($invoice_payment, $file_name);
			}
		}

		try {
			return (bool) Sender::send_mail($from, $to, $args);
		} finally {
			$this->detach_invoice_pdfs();
		}
	}

	/**
	 * Attach an invoice PDF generated directly from the payment model.
	 *
	 * The attachment is added to the next email only: the callback removes
	 * itself once it attaches the file. Callers should also call
	 * detach_invoice_pdfs() after sending, so an email that never reaches
	 * PHPMailer (or does not match the subject) cannot leave it behind.
	 *
	 * @since 2.3.0
	 *
	 * @param \WP_Ultimo\Models\Payment $payment The payment to generate the invoice for.
	 * @param string                    $file_name The name to save the file with.
	 * @param string                    $email_subject Optional. Only attach to an email with this exact subject.
	 * @return void
	 */
	public function attach_invoice_pdf($payment, string $file_name, string $email_subject = ''): void {

		$callback = null;

		$callback = function ($mail) use ($payment, $file_name, $email_subject, &$callback) {

			if ($email_subject && $mail->Subject !== $email_subject) { // phpcs:ignore
				return;
			}

			/*
			 * One email gets one invoice. Stop listening before the PDF is
			 * built, so a failure or a later email cannot trigger it again.
			 */
			$this->detach_invoice_pdf_callback($callback);

			/*
			 * A PDF failure (e.g. a font that mPDF cannot parse) must not
			 * abort wp_mail(). Log it and send the email without the attachment.
			 * Only the exception class and a path-stripped message are logged,
			 * never invoice content or customer data.
			 */
			try {
				$invoice = new \WP_Ultimo\Invoices\Invoice($payment);

				$content = $invoice->get_content();
			} catch (\Throwable $e) {
				wu_log_add(
					'mailer',
					sprintf(
						/* translators: %s: exception class and sanitized message. */
						__('Could not attach the invoice PDF to the email, sending it without the attachment: %s', 'ultimate-multisite'),
						\WP_Ultimo\Invoices\Invoice::get_loggable_error($e)
					),
					LogLevel::ERROR
				);

				return;
			}

			/**
			 * Filters the largest invoice PDF, in bytes, that is attached to an email.
			 *
			 * @since 2.19.0
			 *
			 * @param int                       $max_bytes Maximum PDF size in bytes.
			 * @param \WP_Ultimo\Models\Payment $payment   The payment the invoice belongs to.
			 */
			$max_bytes = (int) apply_filters('wu_invoice_pdf_max_attachment_size', self::INVOICE_PDF_MAX_BYTES, $payment);

			if ($max_bytes > 0 && strlen($content) > $max_bytes) {
				wu_log_add(
					'mailer',
					sprintf(
						/* translators: 1: PDF size in bytes, 2: maximum size in bytes. */
						__('The invoice PDF (%1$d bytes) is over the %2$d byte attachment limit, sending the email without the attachment.', 'ultimate-multisite'),
						strlen($content),
						$max_bytes
					),
					LogLevel::WARNING
				);

				return;
			}

			$mail->addStringAttachment($content, $file_name);
		};

		$this->pending_invoice_attachments[] = $callback;

		add_action('phpmailer_init', $callback);
	}

	/**
	 * Removes one pending invoice attachment callback.
	 *
	 * @since 2.19.0
	 *
	 * @param callable $callback The callback registered by attach_invoice_pdf().
	 * @return void
	 */
	protected function detach_invoice_pdf_callback($callback): void {

		remove_action('phpmailer_init', $callback);

		$this->pending_invoice_attachments = array_values(
			array_filter(
				$this->pending_invoice_attachments,
				fn($pending) => $pending !== $callback
			)
		);
	}

	/**
	 * Removes every invoice attachment that has not been added to an email yet.
	 *
	 * Call it after sending, so an invoice never reaches an unrelated email.
	 *
	 * @since 2.19.0
	 * @return void
	 */
	public function detach_invoice_pdfs(): void {

		foreach ($this->pending_invoice_attachments as $callback) {
			remove_action('phpmailer_init', $callback);
		}

		$this->pending_invoice_attachments = [];
	}

	/**
	 * Add all email fields.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function add_email_fields(): void {

		wu_register_settings_field(
			'emails',
			'sender_header',
			[
				'title' => __('Sender Settings', 'ultimate-multisite'),
				'desc'  => __('Change the settings of the email headers, like from and name.', 'ultimate-multisite'),
				'type'  => 'header',
			]
		);

		wu_register_settings_field(
			'emails',
			'from_name',
			[
				'title'       => __('"From" Name', 'ultimate-multisite'),
				'desc'        => __('How the sender name will appear in emails sent by Ultimate Multisite.', 'ultimate-multisite'),
				'type'        => 'text',
				'placeholder' => get_network_option(null, 'site_name'),
				'default'     => get_network_option(null, 'site_name'),
				'html_attr'   => [
					'v-model' => 'from_name',
				],
			]
		);

		wu_register_settings_field(
			'emails',
			'from_email',
			[
				'title'       => __('"From" E-mail', 'ultimate-multisite'),
				'desc'        => __('How the sender email will appear in emails sent by Ultimate Multisite.', 'ultimate-multisite'),
				'type'        => 'email',
				'placeholder' => get_network_option(null, 'admin_email'),
				'default'     => get_network_option(null, 'admin_email'),
				'html_attr'   => [
					'v-model' => 'from_email',
				],
			]
		);

		wu_register_settings_field(
			'emails',
			'template_header',
			[
				'title' => __('Template Settings', 'ultimate-multisite'),
				'desc'  => __('Change the settings of the email templates.', 'ultimate-multisite'),
				'type'  => 'header',
			]
		);

		wu_register_settings_field(
			'emails',
			'email_template_type',
			[
				'title'     => __('Email Templates Style', 'ultimate-multisite'),
				'desc'      => __('Choose if email body will be sent using the HTML template or in plain text.', 'ultimate-multisite'),
				'type'      => 'select',
				'default'   => 'html',
				'options'   => [
					'html'  => __('HTML Emails', 'ultimate-multisite'),
					'plain' => __('Plain Emails', 'ultimate-multisite'),
				],
				'html_attr' => [
					'v-model' => 'emails_template',
				],
			]
		);

		wu_register_settings_field(
			'emails',
			'expiring_header',
			[
				'title' => __('Expiring Notification Settings', 'ultimate-multisite'),
				'desc'  => __('Change the settings for the expiring notification (trials and subscriptions) emails.', 'ultimate-multisite'),
				'type'  => 'header',
			]
		);

		wu_register_settings_field(
			'emails',
			'expiring_days',
			[
				'title'       => __('Days to Expire', 'ultimate-multisite'),
				'desc'        => __('Select when the "Trial or Membership Expiring" event fires. If you select 3 days, for example, it fires once for every free trial, and every membership that does not renew automatically, ending in the next 3 days. Use 0 to fire when it ends. Memberships are checked hourly.', 'ultimate-multisite'),
				'type'        => 'number',
				'default'     => 3,
				'placeholder' => __('e.g. 3', 'ultimate-multisite'),
				'html_attr'   => [
					'v-model' => 'expiring_days',
					'min'     => 0,
				],
			]
		);
	}

	/**
	 * Register in the global variable all the default system emails.
	 *
	 * @since 2.0.0
	 *
	 * @param array $args System email params.
	 * @return void.
	 */
	public function register_default_system_email($args): void {

		$this->registered_default_system_emails[ $args['slug'] ] = $args;
	}

	/**
	 * Create a system email.
	 *
	 * @since 2.0.0
	 *
	 * @param array|null $args with the system email details to register.
	 * @return Email|null|WP_Error Returns Email object if created, null if already exists or invalid args, or WP_Error on failure.
	 */
	public function create_system_email($args) {

		// Validate that args is an array and has required fields
		if (! is_array($args) || empty($args['slug'])) {
			return null;
		}

		// Check if email already exists
		if ($this->is_created($args['slug'])) {
			return null; // Email already exists, no need to create
		}

		$email_args = wp_parse_args(
			$args,
			[
				'event'              => '',
				'title'              => '',
				'content'            => '',
				'slug'               => '',
				'target'             => 'admin',
				'style'              => 'use_default',
				'send_copy_to_admin' => true,
				'active'             => true,
				'legacy'             => false,
				'date_registered'    => wu_get_current_time('mysql', true),
				'date_modified'      => wu_get_current_time('mysql', true),
				'status'             => 'publish',
			]
		);

		$email = new Email($email_args);

		$saved = $email->save();

		return is_wp_error($saved) ? $saved : $email;
	}

	/**
	 * Register all default system emails.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function create_all_system_emails(): void {
		$system_emails = wu_get_default_system_emails();

		foreach ($system_emails as $email_key => $email_value) {
			$this->create_system_email($email_value);
		}
	}

	/**
	 * Register all default system emails.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function register_all_default_system_emails(): void {
		/*
		 * Checkout Completed - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'payment_received',
				'slug'    => 'payment_received_admin',
				'target'  => 'admin',
				'title'   => '{{payment_email_admin_subject}}',
				'content' => wu_get_template_contents('emails/admin/payment-received'),
			]
		);

		/*
		 * Checkout Completed - Customer
		 */
		$this->register_default_system_email(
			[
				'event'              => 'payment_received',
				'slug'               => 'payment_received_customer',
				'target'             => 'customer',
				'title'              => '{{payment_email_customer_subject}}',
				'content'            => wu_get_template_contents('emails/customer/payment-received'),
				'send_copy_to_admin' => false,
			]
		);

		/*
		 * Site Published - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'site_published',
				'target'  => 'admin',
				'slug'    => 'site_published_admin',
				'title'   => __('A new site was created on your Network!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/admin/site-published'),
			]
		);

		/*
		 * Site Published - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'site_published',
				'target'  => 'customer',
				'slug'    => 'site_published_customer',
				'title'   => __('Your site is ready!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/site-published'),
			]
		);

		/*
		 * Site Published - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'confirm_email_address',
				'target'  => 'customer',
				'slug'    => 'confirm_email_address',
				'title'   => __('Confirm your email address!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/confirm-email-address'),
			]
		);

		/*
		 * Domain Created - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'domain_created',
				'target'  => 'admin',
				'slug'    => 'domain_created_admin',
				'title'   => __('A new domain was added to your Network!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/admin/domain-created'),
			]
		);

		/*
		 * Pending Renewal Payment Created - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'renewal_payment_created',
				'target'  => 'customer',
				'slug'    => 'renewal_payment_created',
				'title'   => __('You have a new pending payment!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/renewal-payment-created'),
			]
		);

		/*
		 * Payment Failed - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'payment_failed',
				'slug'    => 'payment_failed_customer',
				'target'  => 'customer',
				'title'   => __('Your payment could not be processed', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/payment-failed'),
			]
		);

		/*
		 * Payment Failed - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'payment_failed',
				'slug'    => 'payment_failed_admin',
				'target'  => 'admin',
				'title'   => __('A recurring payment has failed!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/admin/payment-failed'),
			]
		);

		/*
		 * Membership Expired - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'membership_expired',
				'slug'    => 'membership_expired_customer',
				'target'  => 'customer',
				'title'   => __('Your membership has expired', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/membership-expired'),
			]
		);

		/*
		 * Membership Expired - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'membership_expired',
				'slug'    => 'membership_expired_admin',
				'target'  => 'admin',
				'title'   => __('A membership has expired!', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/admin/membership-expired'),
			]
		);

		/*
		 * Trial or Membership Expiring - Customer
		 */
		$this->register_default_system_email(
			[
				'event'              => 'membership_expiring',
				'slug'               => 'membership_expiring_customer',
				'target'             => 'customer',
				'title'              => __('Your trial or membership is ending soon', 'ultimate-multisite'),
				'content'            => wu_get_template_contents('emails/customer/membership-expiring'),
				'send_copy_to_admin' => false,
			]
		);

		/*
		 * Demo Site Expiring - Customer
		 */
		$this->register_default_system_email(
			[
				'event'   => 'demo_site_expiring',
				'slug'    => 'demo_site_expiring_customer',
				'target'  => 'customer',
				'title'   => __('Your demo site is about to expire', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/customer/demo-site-expiring'),
			]
		);

		/*
		 * Demo Site Expiring - Admin
		 */
		$this->register_default_system_email(
			[
				'event'   => 'demo_site_expiring',
				'slug'    => 'demo_site_expiring_admin',
				'target'  => 'admin',
				'title'   => __('A demo site is about to expire', 'ultimate-multisite'),
				'content' => wu_get_template_contents('emails/admin/demo-site-expiring'),
			]
		);

		do_action('wu_system_emails_after_register');
	}

	/**
	 * Get a single or all default registered system emails.
	 *
	 * @since 2.0.0
	 *
	 * @param string $slug Default system email slug.
	 * @return array All default system emails.
	 */
	public function get_default_system_emails($slug = '') {
		if (empty($this->registered_default_system_emails)) {
			$this->register_all_default_system_emails();
		}

		if ($slug && isset($this->registered_default_system_emails[ $slug ])) {
			return $this->registered_default_system_emails[ $slug ];
		}

		return $this->registered_default_system_emails;
	}

	/**
	 * Check if the system email already exists.
	 *
	 * @param mixed $slug Email slug to use as reference.
	 * @return bool True if email exists, false otherwise.
	 */
	public function is_created($slug): bool {

		return wu_get_email_by('slug', $slug) !== false;
	}

	/**
	 * Get the default template email.
	 *
	 * @since 2.0.0
	 *
	 * @param string $slug With the event slug.
	 * @return void
	 */
	public function get_event_placeholders($slug = ''): void {

		$placeholders = [];

		if (wu_request('email_event')) {
			$slug = wu_request('email_event');
		}

		if ($slug) {
			$event = wu_get_event_type($slug);

			if ($event) {
				foreach (wu_maybe_lazy_load_payload($event['payload']) as $placeholder => $value) {
					$name = ucwords(str_replace('_', ' ', $placeholder));

					$placeholders[] = [
						'name'        => $name,
						'placeholder' => $placeholder,
					];
				}
			}
		}

		if (wu_request('email_event')) {
			wp_send_json($placeholders);
		}
	}

	/**
	 * Sends a delayed system email when it is due.
	 *
	 * The email is reloaded, so it uses its current content and is skipped if
	 * it was deleted, deactivated, or no longer applies to the membership
	 * (for example after the customer changed plans). Membership and customer
	 * placeholders are refreshed with their current values.
	 *
	 * @since 2.0.0
	 * @since 2.18.0 Receives the email ID and event payload.
	 *
	 * @param int   $email_id The system email ID.
	 * @param array $payload  The payload captured when the event fired.
	 * @return void
	 */
	public function send_schedule_system_email($email_id, $payload = []): void {
		/*
		 * Before 2.18.0 this hook was registered with (to, subject, template)
		 * arguments. Never treat such a job's recipients as an email ID.
		 */
		if ( ! is_numeric($email_id) || ! is_array($payload)) {
			wu_log_add('mailer', __('Skipped a scheduled system email queued in an unsupported format.', 'ultimate-multisite'), LogLevel::WARNING);

			return;
		}

		$email = wu_get_email((int) $email_id);

		if ( ! $email || ! $email->is_active()) {
			return;
		}

		$payload = $this->refresh_scheduled_payload($payload, $email);

		if (false === $payload || ! $email->applies_to_payload($payload)) {
			return;
		}

		/**
		 * Filters whether a delayed system email should still be sent.
		 *
		 * @since 2.18.0
		 *
		 * @param bool  $send    Whether to send the email.
		 * @param Email $email   The system email.
		 * @param array $payload The refreshed event payload.
		 */
		if ( ! apply_filters('wu_send_scheduled_system_email', true, $email, $payload)) {
			return;
		}

		$this->deliver_system_email($email, $payload);
	}

	/**
	 * Rebuilds the model placeholders of a delayed email payload with current values.
	 *
	 * @since 2.18.0
	 *
	 * @param array $payload The stored payload.
	 * @param Email $email   The system email being sent.
	 * @return array|false The refreshed payload, or false if a referenced record no
	 *                     longer exists or a trial/membership term has changed.
	 */
	protected function refresh_scheduled_payload(array $payload, $email) {

		foreach (self::SCHEDULED_PAYLOAD_MODELS as $model => $getter) {
			$id_key = "{$model}_id";

			if ( ! wu_get_isset($payload, $id_key)) {
				continue;
			}

			$object = call_user_func($getter, $payload[ $id_key ]);

			if ( ! $object) {
				return false;
			}

			$payload = array_merge($payload, wu_generate_event_payload($model, $object));
		}

		/*
		 * A delayed expiring email must describe the term it was triggered
		 * for. Skip it after a renewal or upgrade; otherwise refresh the
		 * remaining days.
		 */
		if ('membership_expiring' === $email->get_event() && wu_get_isset($payload, 'expiring_end_date')) {
			$membership = wu_get_isset($payload, 'membership_id') ? wu_get_membership((int) $payload['membership_id']) : false;
			$fields     = $membership ? \WP_Ultimo\Cron::get_instance()->get_expiring_fields($membership) : null;

			if (null === $fields || $fields['expiring_end_date'] !== $payload['expiring_end_date']) {
				return false;
			}

			$payload = array_merge($payload, $fields);
		}

		return $payload;
	}

	/**
	 * Log failures on the WordPress mailer, just so we have a copy of the issues for debugging.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Error $error The error with the mailer.
	 * @return void.
	 */
	public function log_mailer_failure($error): void {

		if (! is_wp_error($error)) {
			return;
		}

		$message = $error->get_error_message();

		/**
		 * Filters the details appended to a mailer-errors log entry.
		 *
		 * The default context includes recipient addresses, the sender and the
		 * subject. Return an empty array to log only the mailer error message.
		 *
		 * @since n.e.x.t
		 *
		 * @param array<int, string> $context Pieces formatted as "label: value".
		 * @param \WP_Error          $error   The error with the mailer.
		 */
		$context = apply_filters('wu_mailer_failure_log_context', $this->get_mailer_failure_context($error), $error);
		$context = is_array($context) ? array_filter($context, 'is_scalar') : [];
		$context = array_map(fn($piece) => (string) preg_replace('/[\r\n]+/', ' ', (string) $piece), $context);

		if ($context) {
			$message .= ' [' . implode('; ', $context) . ']';
		}

		wu_log_add('mailer-errors', $message, LogLevel::ERROR);
	}

	/**
	 * Captures details that WordPress removes while parsing mail headers.
	 *
	 * @since n.e.x.t
	 *
	 * @param array|mixed $mail The current wp_mail() arguments.
	 * @return array|mixed Unchanged wp_mail() arguments.
	 */
	public function capture_mail_attempt($mail) {

		$this->mail_attempt_from   = is_array($mail) ? $this->get_from_header($mail['headers'] ?? []) : '';
		$this->mail_attempt_mailer = null;

		return $mail;
	}

	/**
	 * Records that PHPMailer initialization belongs to the current mail attempt.
	 *
	 * @since n.e.x.t
	 *
	 * @param object $mailer The PHPMailer instance.
	 * @return void
	 */
	public function capture_mailer_for_attempt($mailer): void {

		$this->mail_attempt_mailer = $mailer;
	}

	/**
	 * Builds the extra details logged next to a mailer failure.
	 *
	 * PHPMailer's own message can be generic (e.g. "Could not instantiate mail
	 * function."), so we add the recipients, subject and transport that the
	 * `wp_mail_failed` payload and the PHPMailer instance expose. The message
	 * body and attachments are intentionally left out.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $error The error with the mailer.
	 * @return array<int, string> Pieces formatted as "label: value".
	 */
	protected function get_mailer_failure_context($error): array {

		$data = $error->get_error_data();
		$data = is_array($data) ? $data : [];

		$context = [];

		$recipients = array_filter((array) ($data['to'] ?? []), 'is_scalar');

		if ($recipients) {
			$context[] = 'to: ' . implode(', ', $recipients);
		}

		$from = $this->mail_attempt_from ?: $this->get_from_header($data['headers'] ?? []);
		$from = preg_replace('/[\r\n]+/', ' ', $from);

		if ($from) {
			$context[] = 'from: ' . $from;
		}

		if (isset($data['subject']) && is_scalar($data['subject']) && '' !== (string) $data['subject']) {
			$context[] = 'subject: ' . preg_replace('/[\r\n]+/', ' ', (string) $data['subject']);
		}

		$mailer      = $this->mail_attempt_mailer;
		$mailer_type = '';
		$smtp_host   = '';
		$smtp_port   = null;

		if (is_object($mailer)) {
			$mailer_type = $mailer->Mailer ?? ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			$smtp_host   = $mailer->Host ?? ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			$smtp_port   = $mailer->Port ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		}

		if (! empty($mailer_type) && is_scalar($mailer_type)) {
			$context[] = 'mailer: ' . $mailer_type;

			if ('mail' === $mailer_type) {
				$sendmail_path = ini_get('sendmail_path');

				if ($sendmail_path) {
					$context[] = 'sendmail_path: ' . $sendmail_path;
				}
			} elseif ('smtp' === $mailer_type && ! empty($smtp_host) && is_scalar($smtp_host)) {
				$context[] = 'smtp_host: ' . $smtp_host;

				if (! empty($smtp_port) && is_scalar($smtp_port)) {
					$context[] = 'smtp_port: ' . $smtp_port;
				}
			}
		}

		if (isset($data['phpmailer_exception_code']) && is_scalar($data['phpmailer_exception_code'])) {
			$context[] = 'code: ' . $data['phpmailer_exception_code'];
		}

		return $context;
	}

	/**
	 * Extracts the From header value from the wp_mail headers argument.
	 *
	 * @since n.e.x.t
	 *
	 * @param string|array $headers Headers as passed to wp_mail().
	 * @return string The From value, or an empty string.
	 */
	protected function get_from_header($headers): string {

		if (! is_array($headers) && ! is_scalar($headers)) {
			return '';
		}

		if (! is_array($headers)) {
			$headers = explode("\n", str_replace("\r\n", "\n", (string) $headers));
		}

		$from = '';

		foreach ($headers as $header) {
			if (! is_string($header)) {
				continue;
			}

			$parts = explode(':', $header, 2);

			if (2 === count($parts) && 'from' === strtolower(trim($parts[0]))) {
				$from = trim($parts[1]);
			}
		}

		return $from;
	}
}
