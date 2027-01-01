<?php

/**
 * Email Provider
 *
 * Sends form submissions via email using WordPress wp_mail().
 *
 * @package StreameryForms\Providers
 * @since 1.0.0
 */

namespace StreameryForms\Providers;

use StreameryForms\Core\EmailLogger;
use StreameryForms\Core\EmailTemplates;
use StreameryForms\Core\Debug;
use StreameryForms\Delivery\DeliveryContext;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\Redactor;

defined('ABSPATH') || exit;

/**
 * Email Provider Class
 *
 * Handles email notifications for form submissions.
 */
class Email extends AbstractProvider
{
    /**
     * Recipient picked by the page (Core\Recipients): not used.
     */
    public const RECIPIENT_IGNORE = 'ignore';

    /**
     * Recipient picked by the page replaces the feed's address.
     */
    public const RECIPIENT_REPLACE = 'replace';

    /**
     * Recipient picked by the page is added to the feed's address.
     */
    public const RECIPIENT_ADD = 'add';

    /**
     * Most addresses in To.
     */
    private const MAX_RECIPIENTS = 20;

    /**
     * Most addresses in Cc.
     */
    private const MAX_CC = 10;

    /**
     * Recipient picked by the page while a message is built, for the
     * {recipient_name} and {recipient_email} placeholders.
     *
     * @var array
     */
    private $current_recipient = array();

    /**
     * Returns the unique slug of the provider.
     *
     * @return string
     */
    public function get_slug(): string
    {
        return 'email';
    }

    /**
     * Returns the display name of the provider.
     *
     * @return string
     */
    public function get_title(): string
    {
        return __('Email Notification', 'streamery-forms');
    }

    /**
     * Mails run in the background (concept section 2, decision 5).
     *
     * @param string|null $action_type Unused.
     * @return string
     */
    public function get_execution_mode(?string $action_type = null): string
    {
        return self::EXECUTION_ASYNC;
    }

    /**
     * Background delivery: one wp_mail() call. A false result is retried by
     * the queue (a duplicate mail is possible if the server sent it anyway);
     * an invalid recipient or sender is final. The mail log entry of this
     * attempt is linked to the delivery.
     *
     * @param DeliveryContext $ctx Delivery context.
     * @return DeliveryResult
     */
    public function deliver(DeliveryContext $ctx): DeliveryResult
    {
        return $this->with_submission_meta($ctx->get_meta(), function () use ($ctx) {
            $message = $this->build_message(
                $ctx->get_submission_data(),
                $this->settings_with_meta($ctx),
                $ctx->get_form_identifier()
            );

            if (isset($message['error'])) {
                return DeliveryResult::fail($message['error'], $message['message']);
            }

            $request = $this->describe_message($message);

            $mail_error = '';
            $on_failure = function ($error) use (&$mail_error) {
                if ($error instanceof \WP_Error) {
                    $mail_error = $error->get_error_message();
                }
            };

            add_action('wp_mail_failed', $on_failure, 5, 1);
            EmailLogger::set_delivery_id($ctx->get_delivery_id());

            try {
                $sent = wp_mail($message['to'], $message['subject'], $message['body'], $message['headers'], $message['attachments']);
            } finally {
                EmailLogger::set_delivery_id(0);
                remove_action('wp_mail_failed', $on_failure, 5);
            }

            if ($sent) {
                return DeliveryResult::ok('sent', '', $request);
            }

            return DeliveryResult::retry(
                'wp_mail_failed',
                '' !== $mail_error ? $mail_error : __('wp_mail() returned false. Check the mail configuration of the site.', 'streamery-forms'),
                $request,
                '' !== $mail_error ? array('error' => $mail_error) : array()
            );
        });
    }

    /**
     * A form may only set Reply-To to the placeholder of one of its fields
     * (or empty), never to a fixed address: Reply-To values in block
     * attributes come from post authors, not from admins.
     *
     * @param array $requested Raw per-form settings overrides.
     * @return array
     */
    public function filter_form_settings_overrides(array $requested): array
    {
        $allowed = parent::filter_form_settings_overrides($requested);

        if (array_key_exists('reply_to', $allowed) && ! self::is_field_placeholder((string) $allowed['reply_to'])) {
            unset($allowed['reply_to']);
        }

        return $allowed;
    }

    /**
     * Whether a value is empty or exactly one placeholder like {email}.
     *
     * @param string $value Value.
     * @return bool
     */
    public static function is_field_placeholder(string $value): bool
    {
        return '' === $value || 1 === preg_match('/^\{[A-Za-z0-9_\-\[\]]{1,191}\}$/', $value);
    }

    /**
     * Fixes the recipients at submit time: a delivery that runs later (or a
     * retry) sends to the addresses of the submission, even if the page's
     * contact or a filter would give another address by then.
     *
     * @param array  $context         Submit-time context.
     * @param array  $settings        Feed settings.
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @return array
     */
    public function capture_delivery_context(array $context, array $settings, array $submission_data, string $form_identifier): array
    {
        $recipients = $this->with_submission_meta($context, function () use ($settings, $submission_data, $form_identifier) {
            return $this->resolve_recipients($submission_data, $settings, $form_identifier);
        });

        // Nothing valid: keep it open, so a retry after fixing the feed works.
        if (! empty($recipients)) {
            $context['email_recipients'] = $recipients;
        }

        return $context;
    }

    /**
     * To addresses of a message: the feed's address (placeholders allowed,
     * several separated by commas), the recipient picked by the page
     * according to the feed's recipient_mode, then the filter
     * streamery-forms/email/recipients. Every address is validated.
     *
     * @param array  $submission_data Form data.
     * @param array  $settings        Feed settings.
     * @param string $form_identifier Form identifier.
     * @return array<int, string>
     */
    public function resolve_recipients(array $submission_data, array $settings, string $form_identifier): array
    {
        $to       = $this->parse_address_list((string) ($settings['to_email'] ?? ''), $submission_data, $form_identifier, self::MAX_RECIPIENTS);
        $selected = $this->selected_recipient($settings);
        $mode     = (string) ($settings['recipient_mode'] ?? self::RECIPIENT_IGNORE);

        if (! empty($selected)) {
            if (self::RECIPIENT_REPLACE === $mode) {
                $to = array($selected['email']);
            } elseif (self::RECIPIENT_ADD === $mode) {
                $to[] = $selected['email'];
            }
        }

        /**
         * Filters the To addresses of an e-mail notification. Runs when the
         * submission is received; for background delivery the result is
         * stored with the delivery and used for every attempt.
         *
         * @param array<int, string> $to              Addresses.
         * @param string             $form_identifier Form identifier.
         * @param array              $submission_data Form data.
         * @param array              $page            {
         *     @type int        $post_id   Post the form was submitted on (0 if unknown).
         *     @type string     $page_url  URL of the page (referer), may be empty.
         *     @type array|null $recipient Recipient picked by the page: ref, label, email.
         *     @type int        $feed_id   E-mail feed.
         * }
         */
        $filtered = apply_filters('streamery-forms/email/recipients', $to, $form_identifier, $submission_data, $this->page_context($settings));

        return $this->clean_addresses(is_array($filtered) ? $filtered : array(), self::MAX_RECIPIENTS);
    }

    /**
     * Recipient picked by the page: from the submit-time data while a
     * delivery runs, otherwise from the settings of the request.
     *
     * @param array $settings Feed settings.
     * @return array{ref?: string, label?: string, email?: string} Empty if none.
     */
    private function selected_recipient(array $settings): array
    {
        if (is_array($this->submission_meta)) {
            $recipient = $this->submission_meta['recipient'] ?? null;
        } else {
            $recipient = $settings['_recipient'] ?? null;
        }

        if (! is_array($recipient) || empty($recipient['email']) || ! is_email((string) $recipient['email'])) {
            return array();
        }

        return array(
            'ref'   => (string) ($recipient['ref'] ?? ''),
            'label' => (string) ($recipient['label'] ?? ''),
            'email' => (string) $recipient['email'],
        );
    }

    /**
     * Page data passed to the recipients filter.
     *
     * @param array $settings Feed settings.
     * @return array
     */
    private function page_context(array $settings): array
    {
        $meta     = is_array($this->submission_meta) ? $this->submission_meta : array();
        $selected = $this->selected_recipient($settings);

        return array(
            'post_id'   => (int) ($meta['wp_post_id'] ?? ($settings['wp_post_id'] ?? 0)),
            'page_url'  => (string) ($meta['page_url'] ?? ($settings['_page_url'] ?? '')),
            'recipient' => ! empty($selected) ? $selected : null,
            'feed_id'   => (int) ($settings['_feed_id'] ?? 0),
        );
    }

    /**
     * Splits a list of addresses (comma, semicolon or line break), replaces
     * placeholders in each part and keeps the valid ones. A placeholder has
     * to resolve to exactly one address: a submitted value with several
     * addresses is dropped, not split.
     *
     * @param string $raw             Setting value.
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @param int    $max             Most addresses.
     * @return array<int, string>
     */
    private function parse_address_list(string $raw, array $submission_data, string $form_identifier, int $max): array
    {
        $addresses = array();

        foreach (preg_split('/[,;\r\n]+/', $raw) ?: array() as $part) {
            $part = trim($part);
            if ('' === $part) {
                continue;
            }

            $value = trim($this->replace_placeholders($part, $submission_data, $form_identifier));
            if ('' === $value || ! is_email($value)) {
                Debug::log(sprintf(
                    'Streamery Forms Email Provider: ignored address "%s" (resolved to "%s").',
                    $part,
                    $value
                ));
                continue;
            }

            $addresses[] = $value;
        }

        return $this->clean_addresses($addresses, $max);
    }

    /**
     * Valid, unique addresses (case-insensitive), at most $max.
     *
     * @param array $addresses Addresses.
     * @param int   $max       Most addresses.
     * @return array<int, string>
     */
    private function clean_addresses(array $addresses, int $max): array
    {
        $clean = array();

        foreach ($addresses as $address) {
            if (! is_string($address)) {
                continue;
            }

            $address = trim($address);
            if ('' === $address || ! is_email($address)) {
                continue;
            }

            $address = sanitize_email($address);
            $key     = strtolower($address);

            if ('' === $address || isset($clean[$key])) {
                continue;
            }

            $clean[$key] = $address;

            if (count($clean) >= $max) {
                break;
            }
        }

        return array_values($clean);
    }

    /**
     * Adds {recipient_name} and {recipient_email} (the recipient picked by
     * the page) to the placeholders of the base class.
     *
     * @param string $content         Content.
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @param bool   $escape_values   Whether values are HTML-escaped.
     * @return string
     */
    protected function replace_placeholders(
        string $content,
        array $submission_data,
        string $form_identifier,
        bool $escape_values = false
    ): string {
        if (false !== strpos($content, '{recipient_')) {
            $name    = (string) ($this->current_recipient['label'] ?? '');
            $email   = (string) ($this->current_recipient['email'] ?? '');
            $content = str_replace(
                array('{recipient_name}', '{recipient_email}'),
                array($escape_values ? esc_html($name) : $name, $escape_values ? esc_html($email) : $email),
                $content
            );
        }

        return parent::replace_placeholders($content, $submission_data, $form_identifier, $escape_values);
    }

    /**
     * What is stored with the attempt: addresses, subject, headers, body
     * (cut to 64 KB) and only name and size of attachments.
     *
     * @param array $message Result of build_message().
     * @return array
     */
    private function describe_message(array $message): array
    {
        $headers = array();
        foreach ($message['headers'] as $line) {
            $parts = explode(':', (string) $line, 2);
            if (2 === count($parts)) {
                $headers[trim($parts[0])] = trim($parts[1]);
            }
        }

        $files = array();
        foreach ($message['attachments'] as $path) {
            $files[] = array(
                'name' => basename((string) $path),
                'size' => is_file((string) $path) ? (int) filesize((string) $path) : 0,
            );
        }

        $body = Redactor::body((string) $message['body']);

        return array(
            'to'             => $message['to'],
            'from'           => $message['from_name'] . ' <' . $message['from_email'] . '>',
            'subject'        => $message['subject'],
            'headers'        => Redactor::headers($headers),
            'body'           => $body['body'],
            'body_truncated' => $body['truncated'],
            'body_bytes'     => $body['bytes'],
            'attachments'    => $files,
        );
    }

    /**
     * Processes a form submission.
     *
     * @param array  $submission_data The form data
     * @param array  $provider_settings The individual settings for this provider
     * @param string $form_identifier The form identifier
     * @return bool Success of processing
     */
    public function process_submission(
        array $submission_data,
        array $provider_settings,
        string $form_identifier
    ): bool {
        $message = $this->build_message($submission_data, $provider_settings, $form_identifier);
        if (isset($message['error'])) {
            return false;
        }

        if (! empty($message['attachments'])) {
            Debug::log(sprintf(
                'Streamery Forms Email Provider: Attaching %d file(s) to email',
                count($message['attachments'])
            ));
        }

        $result = wp_mail($message['to'], $message['subject'], $message['body'], $message['headers'], $message['attachments']);

        if ($result) {
            Debug::log(sprintf('Streamery Forms Email Provider: Email sent successfully to %s', $message['to']));
        } else {
            Debug::log(sprintf('Streamery Forms Email Provider Error: wp_mail() failed for %s. Check WordPress mail configuration.', $message['to']));
        }

        return $result;
    }

    /**
     * Builds recipient, subject, body, headers and attachments of the mail.
     *
     * @param array  $submission_data   The form data.
     * @param array  $provider_settings The provider settings.
     * @param string $form_identifier   The form identifier.
     * @return array Mail parts, or array{error: string, message: string} if
     *               recipient or sender are invalid.
     */
    private function build_message(array $submission_data, array $provider_settings, string $form_identifier): array
    {
        $this->current_recipient = $this->selected_recipient($provider_settings);

        // 1. Recipients: fixed at submit time for background deliveries (see
        // capture_delivery_context()), otherwise resolved now.
        $stored = is_array($this->submission_meta) ? ($this->submission_meta['email_recipients'] ?? null) : null;
        $to_list = is_array($stored)
            ? $this->clean_addresses($stored, self::MAX_RECIPIENTS)
            : $this->resolve_recipients($submission_data, $provider_settings, $form_identifier);
        $to_email = implode(', ', $to_list);

        // Subject is a plain-text mail header, not HTML -- never escaped.
        $subject = $this->replace_placeholders(
            $provider_settings['subject'] ?? '',
            $submission_data,
            $form_identifier
        );

        // Form-level override: use_provider_layout = false means use override content as full body
        $form_use_provider_layout = isset($provider_settings['_form_use_provider_layout']) ? (bool) $provider_settings['_form_use_provider_layout'] : true;
        $form_content_raw         = isset($provider_settings['_form_content']) ? $provider_settings['_form_content'] : '';

        // Everything below builds the text/html email body, so submission values
        // are HTML-escaped (escape_values: true) before substitution.
        if ($form_content_raw !== '' && ! $form_use_provider_layout) {
            // Full body from form override (replace placeholders in content)
            $body = $this->replace_placeholders($form_content_raw, $submission_data, $form_identifier, true);
        } else {
            // Build body from template or regular body
            $template_name = $provider_settings['email_template'] ?? '';

            if (!empty($template_name) && $template_name !== 'custom') {
                // Load template content
                $template_content = EmailTemplates::get_template_content($template_name);
                if ($template_content !== false) {
                    // Resolve {content}: form override (after placeholder replace) or default {all_fields}
                    $injected_content = $this->format_all_fields($submission_data);
                    if ($form_content_raw !== '') {
                        $injected_content = $this->replace_placeholders($form_content_raw, $submission_data, $form_identifier, true);
                    }
                    $template_content = str_replace('{content}', $injected_content, $template_content);
                    // Also support legacy {all_fields} in templates
                    $template_content = str_replace('{all_fields}', $this->format_all_fields($submission_data), $template_content);
                    $body = $this->replace_placeholders($template_content, $submission_data, $form_identifier, true);
                } else {
                    // Template not found, fall back to regular body
                    Debug::log(sprintf(
                            'Streamery Forms Email Provider: Template "%s" not found, using regular body.',
                            $template_name
                        ));
                    $body = $this->replace_placeholders(
                        $provider_settings['body'] ?? '',
                        $submission_data,
                        $form_identifier,
                        true
                    );
                }
            } else {
                // No template or custom: use body; if it contains {content}, replace with form content or all_fields
                $body_raw = $provider_settings['body'] ?? '';
                $injected_content = $this->format_all_fields($submission_data);
                if ($form_content_raw !== '') {
                    $injected_content = $this->replace_placeholders($form_content_raw, $submission_data, $form_identifier, true);
                }
                $body_raw = str_replace('{content}', $injected_content, $body_raw);
                $body_raw = str_replace('{all_fields}', $this->format_all_fields($submission_data), $body_raw);
                $body = $this->replace_placeholders($body_raw, $submission_data, $form_identifier, true);
            }
        }

        // Replace placeholders in from_email BEFORE validation (plain text -- never escaped)
        $from_email_raw = $this->replace_placeholders(
            $provider_settings['from_email'] ?? get_option('admin_email'),
            $submission_data,
            $form_identifier
        );
        $from_email = sanitize_email($from_email_raw);

        // From name is a plain-text mail header, not HTML -- never escaped.
        $from_name = sanitize_text_field(
            $this->replace_placeholders(
                \StreameryForms\Core\SiteName::decode((string) ($provider_settings['from_name'] ?? get_bloginfo('name'))),
                $submission_data,
                $form_identifier
            )
        );

        Debug::log(sprintf(
                'Streamery Forms Email Provider: Starting email processing for form "%s"',
                $form_identifier
            ));
        Debug::log(sprintf(
                'Streamery Forms Email Provider: To: %s, From: %s <%s>, Subject: %s',
                $to_email,
                $from_name,
                $from_email,
                $subject
            ));

        // Validation
        if (empty($to_list)) {
            Debug::log(sprintf(
                'Streamery Forms Email Provider Error: no valid recipient. to_email: "%s". A placeholder must resolve to one valid address; {form_primary_mail} needs an e-mail field with a valid address.',
                (string) ($provider_settings['to_email'] ?? '')
            ));
            return array('error' => 'invalid_recipient', 'message' => __('The recipient address is missing or invalid.', 'streamery-forms'));
        }

        // Validate from_email after placeholder replacement
        if (empty($from_email) || ! is_email($from_email)) {
            Debug::log(sprintf(
                    'Streamery Forms Email Provider Error: Invalid from_email address after placeholder replacement. Original: "%s", Replaced: "%s"',
                    $provider_settings['from_email'] ?? '',
                    $from_email_raw
                ));
            return array('error' => 'invalid_sender', 'message' => __('The sender address is missing or invalid.', 'streamery-forms'));
        }

        // 2. Create headers
        $headers = array(
            'From: ' . $from_name . ' <' . $from_email . '>',
            'Content-Type: text/html; charset=UTF-8',
        );

        // Reply-To: one address, e.g. {email} for the submitter's field.
        // An address that does not resolve is left out, the mail still goes.
        $reply_to = $this->parse_address_list((string) ($provider_settings['reply_to'] ?? ''), $submission_data, $form_identifier, 1);
        if (! empty($reply_to)) {
            $headers[] = 'Reply-To: ' . $reply_to[0];
        }

        // Cc: validated like To; addresses already in To are dropped.
        $cc = array();
        foreach ($this->parse_address_list((string) ($provider_settings['cc'] ?? ''), $submission_data, $form_identifier, self::MAX_CC) as $address) {
            if (! in_array(strtolower($address), array_map('strtolower', $to_list), true)) {
                $cc[] = $address;
            }
        }
        if (! empty($cc)) {
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }

        // 3. Collect file attachments (resolved only from server-verified upload data --
        // see Controllers\Submissions\Actions, which strips any client-supplied
        // attachment_id/path/url before a provider ever sees submission_data).
        $attachments = $this->get_file_attachments($submission_data);

        return array(
            'to'          => $to_email,
            'cc'          => $cc,
            'reply_to'    => $reply_to[0] ?? '',
            'subject'     => $subject,
            'body'        => $body,
            'headers'     => $headers,
            'attachments' => $attachments,
            'from_email'  => $from_email,
            'from_name'   => $from_name,
        );
    }

    /**
     * Returns the field definitions for the settings.
     *
     * @return array Array of field definitions
     */
    public function get_settings_fields(): array
    {
        return array(
            array(
                'name'        => 'to_email',
                'label'       => __('Email Address', 'streamery-forms'),
                'type'        => 'email',
                'required'    => true,
                'default'     => '',
                'description' => __('Email address to which the notification will be sent. Separate several addresses with commas.', 'streamery-forms'),
                'placeholder' => 'admin@example.com',
            ),
            array(
                'name'                => 'recipient_mode',
                'label'               => __('Recipient chosen by the page', 'streamery-forms'),
                'type'                => 'select',
                'required'            => false,
                'default'             => self::RECIPIENT_IGNORE,
                'description'         => __('A form can pick a recipient from the recipient list (Settings > Recipients), e.g. the contact person of the page. Choose what this notification does with it. Leave it on "Ignore" for confirmations to the submitter.', 'streamery-forms'),
                'options'             => array(
                    array('value' => self::RECIPIENT_IGNORE, 'label' => __('Ignore', 'streamery-forms')),
                    array('value' => self::RECIPIENT_REPLACE, 'label' => __('Send to it instead of the address above', 'streamery-forms')),
                    array('value' => self::RECIPIENT_ADD, 'label' => __('Send to it in addition', 'streamery-forms')),
                ),
                // Not per form: a block attribute must not redirect where the
                // feed's notifications go (form authors are not admins).
                'allow_form_override' => false,
            ),
            array(
                'name'                => 'reply_to',
                'label'               => __('Reply-To', 'streamery-forms'),
                'type'                => 'text',
                'required'            => false,
                'default'             => '',
                'description'         => __('Address replies go to, e.g. {form_primary_mail} or the placeholder of an e-mail field. Left out if it does not resolve to a valid address.', 'streamery-forms'),
                'placeholder'         => '{form_primary_mail}',
                // Per form only as a field placeholder, see filter_form_settings_overrides().
                'allow_form_override' => true,
            ),
            array(
                'name'                => 'cc',
                'label'               => __('CC', 'streamery-forms'),
                'type'                => 'text',
                'required'            => false,
                'default'             => '',
                'description'         => __('Copies, separated by commas (up to 10). Placeholders are allowed; each must resolve to one valid address, others are left out.', 'streamery-forms'),
                // Not per form: an author could copy every submission to themselves.
                'allow_form_override' => false,
            ),
            array(
                'name'        => 'subject',
                'label'       => __('Subject', 'streamery-forms'),
                'type'        => 'text',
                'required'    => true,
                'default'     => __('New Form Submission: {form_title}', 'streamery-forms'),
                'description' => __('Email subject. Placeholders like {form_title} will be replaced.', 'streamery-forms'),
            ),
            array(
                'name'        => 'body',
                'label'       => __('Message', 'streamery-forms'),
                'type'        => 'textarea',
                'required'    => true,
                'default'     => '{all_fields}',
                'description' => __('Email message. HTML allowed. Placeholders like {field_name} will be replaced. Use {content} to inject form-specific content when the form has "Use provider layout" enabled.', 'streamery-forms'),
                'rows'        => 6,
            ),
            array(
                'name'        => 'from_email',
                'label'       => __('From Email', 'streamery-forms'),
                'type'        => 'text',
                'required'    => false,
                'default'     => get_option('admin_email'),
                'description' => __('Email address of the sender. Placeholders like {field_email} can be used.', 'streamery-forms'),
            ),
            array(
                'name'        => 'from_name',
                'label'       => __('From Name', 'streamery-forms'),
                'type'        => 'text',
                'required'    => false,
                'default'     => \StreameryForms\Core\SiteName::plain(),
                'description' => __('Name of the sender.', 'streamery-forms'),
            ),
            // Email Template Settings (internal use only)
            array(
                'name'        => 'email_template',
                'label'       => __('Template', 'streamery-forms'),
                'type'        => 'text',
                'required'    => false,
                'default'     => '',
                'description' => __('Template name (internal use).', 'streamery-forms'),
            ),
        );
    }

    /**
     * Extracts file attachments from submission data.
     *
     * Deliberately does not trust attachment_id or an arbitrary path/url from
     * the submission payload -- Controllers\Submissions\Actions has already
     * resolved every file field from its upload token, so the 'url' present
     * here can only be one this site generated for a file it actually wrote
     * to wp-content/uploads/streamery-forms/. This never fetches a remote URL.
     *
     * @param array $submission_data The form submission data.
     * @return array Array of local file paths for wp_mail() attachments.
     */
    private function get_file_attachments(array $submission_data): array
    {
        $attachments = array();
        $upload_dir  = wp_upload_dir();

        foreach ($submission_data as $field_value) {
            if (! is_array($field_value) || empty($field_value) || ! is_array($field_value[0]) || ! isset($field_value[0]['url'])) {
                continue;
            }

            foreach ($field_value as $file_data) {
                if (! isset($file_data['url']) || ! is_string($file_data['url'])) {
                    continue;
                }

                if (strpos($file_data['url'], $upload_dir['baseurl']) !== 0) {
                    continue;
                }

                $file_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $file_data['url']);
                $real_path = realpath($file_path);
                $real_base = realpath($upload_dir['basedir']);

                // Containment check: the resolved path must stay inside the uploads dir.
                if ($real_path && $real_base && 0 === strpos($real_path, $real_base) && is_file($real_path)) {
                    $attachments[] = $real_path;
                }
            }
        }

        return $attachments;
    }
}
