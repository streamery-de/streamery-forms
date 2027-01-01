<?php

/**
 * Submission Handler
 *
 * Orchestrates form submission processing through multiple providers.
 *
 * @package StreameryForms\Controllers\Submissions
 * @since 1.0.0
 */

namespace StreameryForms\Controllers\Submissions;

use StreameryForms\Core\Debug;
use StreameryForms\Core\FormRegistry;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Mailboxes;
use StreameryForms\Models\Providers;
use StreameryForms\Providers\AbstractProvider;
use StreameryForms\Providers\Database;
use StreameryForms\Providers\Registry;

defined('ABSPATH') || exit;

/**
 * Submission Handler Class
 *
 * Runs a submission through the provider feeds the *server* has resolved for
 * that form (see Core\FormRegistry). Required feeds -- currently the database
 * provider -- always run first, so an optional integration failing later can
 * never lose the submission.
 */
class Handler
{
    /**
     * Whether process() stored an entry, even if it failed afterwards.
     *
     * @var bool
     */
    private $stored_entry = false;

    /**
     * Whether the last process() call stored an entry. It can be true for a
     * failed submission: another required provider may fail after the database.
     *
     * @return bool
     */
    public function has_stored_entry(): bool
    {
        return $this->stored_entry;
    }

    /**
     * Processes a form submission.
     *
     * Required feeds (the database) and providers that run synchronously
     * (third-party providers that have not opted in to background delivery)
     * run in the request, as before. Every other active feed gets a row in
     * the deliveries table and is started by the Dispatcher: in the
     * background, or in the request when the delivery mode says sync. Feeds
     * skipped by their condition are recorded as skipped.
     *
     * Deliveries hang off the stored entry. If no entry was stored (the
     * database feed failed), the background feeds run in the request as
     * before, so nothing that used to be sent is lost.
     *
     * @param array  $submission_data The form data.
     * @param string $form_identifier The form identifier.
     * @param array  $form_config     Server-resolved form config from FormRegistry.
     * @return array Result with success, errors, results.
     */
    public function process(array $submission_data, string $form_identifier, array $form_config = array()): array
    {
        $this->stored_entry = false;

        $errors  = array();
        $results = array();

        $registry      = Registry::get_instance();
        $form_registry = FormRegistry::get_instance();

        $config    = $form_config['config'] ?? array();
        $post_id   = isset($form_config['post_id']) ? (int) $form_config['post_id'] : 0;
        // Recipient the page picked from the server-side list (Core\Recipients).
        $recipient = is_array($form_config['recipient'] ?? null) ? $form_config['recipient'] : array();
        $overrides = isset($config['provider_overrides']) && is_array($config['provider_overrides'])
            ? $config['provider_overrides']
            : array();

        // Required feeds first, then the form's own feeds. Both come from the
        // server-side index, never from the request.
        $feed_ids = $form_registry->resolve_provider_feed_ids($config);

        if (empty($feed_ids)) {
            $errors[] = __('No provider is configured for this form.', 'streamery-forms');
            return $this->compile($submission_data, $form_identifier, $results, $errors, false);
        }

        $feeds = $this->load_feeds($feed_ids);

        // A required provider that has no active feed at all is a
        // misconfiguration we must not silently swallow.
        $required_slugs = $registry->get_required_provider_slugs();
        $present_slugs  = array();
        foreach ($feeds as $feed) {
            $present_slugs[] = (string) ($feed->provider_type ?? '');
        }
        foreach ($required_slugs as $slug) {
            if (! in_array($slug, $present_slugs, true)) {
                $errors[] = sprintf(
                    /* translators: %s: provider slug. */
                    __('Required provider "%s" has no active feed.', 'streamery-forms'),
                    $slug
                );
            }
        }

        $required_failed = ! empty($errors);
        $inline          = array(); // Feeds that run in the request.
        $background      = array(); // Feeds to deliver via the deliveries table.
        $skipped         = array(); // Feeds skipped by their condition.

        // Sort the feeds first, so the deliveries can be recorded as soon as
        // the entry exists, whatever the position of the other feeds.
        foreach ($feeds as $feed) {
            $feed_id       = (int) $feed->id;
            $provider_slug = (string) ($feed->provider_type ?? '');
            $provider      = $registry->get_provider($provider_slug);
            $result_key    = $provider_slug . '_' . $feed_id;

            if (! $provider) {
                $errors[] = sprintf(
                    /* translators: %s: provider slug. */
                    __('Provider "%s" not found.', 'streamery-forms'),
                    $provider_slug
                );
                continue;
            }

            $is_required = $provider->is_required();
            $override    = isset($overrides[$feed_id]) && is_array($overrides[$feed_id]) ? $overrides[$feed_id] : array();

            // Conditional logic can skip an optional feed, but never a required one.
            if (! $is_required && ! empty($override['conditional_show'])) {
                if (! ConditionalEvaluator::evaluate_config($override['conditional_show'], $submission_data)) {
                    $results[$result_key] = array(
                        'success'  => true,
                        'provider' => $provider->get_title(),
                        'skipped'  => true,
                        'reason'   => 'conditional_not_met',
                    );
                    $skipped[] = $feed;
                    continue;
                }
            }

            $item = array(
                'feed'     => $feed,
                'provider' => $provider,
                'override' => $override,
            );

            $action_type = isset($feed->action_type) ? (string) $feed->action_type : null;

            if (! $is_required && AbstractProvider::EXECUTION_ASYNC === $provider->get_execution_mode($action_type)) {
                $background[] = $item;
            } else {
                $inline[] = $item;
            }
        }

        $entry_id   = 0;
        $queued     = array(); // delivery_id => result key
        $dispatcher = Dispatcher::get_instance();
        $mode       = null;

        foreach ($inline as $item) {
            $feed        = $item['feed'];
            $provider    = $item['provider'];
            $feed_id     = (int) $feed->id;
            $is_required = $provider->is_required();

            $settings = $this->build_settings($provider, $feed, $item['override'], $config, $post_id, $feed_id, $form_identifier);
            $settings = $this->with_request_context($settings, $recipient);
            $outcome  = $this->run_now($provider, $submission_data, $settings, $form_identifier, $is_required);

            $results[$provider->get_slug() . '_' . $feed_id] = $outcome['result'];
            if (null !== $outcome['error']) {
                $errors[] = $outcome['error'];
                if ($is_required) {
                    $required_failed = true;
                }
            }

            // The deliveries of this submission hang off the first stored entry.
            if (0 !== $entry_id || ! $provider instanceof Database || ! $outcome['result']['success']) {
                continue;
            }

            $this->stored_entry = true;

            $entry_id = $provider->get_last_entry_id();
            if ($entry_id <= 0) {
                continue;
            }

            // Record (and queue) them now: a later feed in this request may
            // die with a fatal error or time out.
            $context = $this->capture_context($config, $overrides, $post_id, $form_identifier, $recipient);
            if (! empty($form_config['recipient_rejected'])) {
                $context['recipient_rejected'] = true;
            }

            foreach ($skipped as $skipped_feed) {
                $this->create_delivery($entry_id, $skipped_feed, $context, Deliveries::STATUS_SKIPPED);
            }

            $mode       = Dispatcher::effective_mode();
            $unrecorded = array();

            foreach ($background as $pending) {
                $feed_context = $this->capture_feed_context($pending, $context, $config, $post_id, $submission_data, $form_identifier);
                $delivery_id  = $this->create_delivery($entry_id, $pending['feed'], $feed_context, Deliveries::STATUS_PENDING);

                if ($delivery_id <= 0) {
                    $unrecorded[] = $pending;
                    continue;
                }

                $dispatcher->secure($delivery_id, $mode);

                $result_key           = $pending['provider']->get_slug() . '_' . (int) $pending['feed']->id;
                $queued[$delivery_id] = $result_key;
                $results[$result_key] = array(
                    'success'  => true,
                    'provider' => $pending['provider']->get_title(),
                    'required' => false,
                    'queued'   => true,
                );
            }

            // Whatever could not be recorded is sent right away below.
            $background = $unrecorded;

            $this->announce_stored($entry_id, $submission_data, $form_identifier, $form_config);
        }

        // Feeds without a delivery record -- no entry (the database feed failed
        // or is missing) or the row could not be inserted -- run in the
        // request as before instead of being dropped.
        foreach ($background as $item) {
            $feed     = $item['feed'];
            $provider = $item['provider'];
            $settings = $this->build_settings($provider, $feed, $item['override'], $config, $post_id, (int) $feed->id, $form_identifier);
            $settings = $this->with_request_context($settings, $recipient);
            $outcome  = $this->run_now($provider, $submission_data, $settings, $form_identifier, false);

            $results[$provider->get_slug() . '_' . (int) $feed->id] = $outcome['result'];
            if (null !== $outcome['error']) {
                $errors[] = $outcome['error'];
            }
        }

        if (! empty($queued)) {
            $outcomes = $dispatcher->dispatch(array_keys($queued), $mode);

            // Sync mode: report what happened, like the old in-request path.
            foreach ($outcomes as $delivery_id => $outcome) {
                if (! $outcome instanceof DeliveryResult || ! isset($queued[$delivery_id])) {
                    continue;
                }

                $result_key = $queued[$delivery_id];
                $results[$result_key]['success'] = $outcome->is_success();
                $results[$result_key]['queued']  = false;

                if (! $outcome->is_success()) {
                    $results[$result_key]['code'] = $outcome->get_code();
                    $errors[] = $this->failure_message($results[$result_key]['provider']);
                }
            }
        }

        // Success means every *required* provider succeeded. An optional feed
        // (mail, webhook) failing is logged and surfaced in the admin, but the
        // visitor still gets a success response -- their submission is stored.
        return $this->compile($submission_data, $form_identifier, $results, $errors, ! $required_failed);
    }

    /**
     * Tells add-ons that a submission was stored. The visitor's submission is
     * safe at this point, so a failing callback is logged and not reported as
     * a failed submission.
     *
     * @param int    $entry_id        Entry ID.
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @param array  $form_config     Server-resolved form config.
     * @return void
     */
    private function announce_stored(int $entry_id, array $submission_data, string $form_identifier, array $form_config): void
    {
        try {
            /**
             * Fires once per submission, after the entry was stored and its
             * deliveries were recorded, before they are sent. Runs in the
             * submit request; keep callbacks short.
             *
             * @param int    $entry_id        Entry ID.
             * @param array  $submission_data Validated form data.
             * @param string $form_identifier Form identifier.
             * @param array  $form_config     Server-resolved form: config, fields, post_id.
             */
            do_action('streamery-forms/submission_stored', $entry_id, $submission_data, $form_identifier, $form_config);
        } catch (\Throwable $e) {
            Debug::log('Streamery Forms Handler: a streamery-forms/submission_stored callback threw ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * Runs one feed in the request (required feeds, sync providers, and the
     * fallback when no delivery can be recorded).
     *
     * @param AbstractProvider $provider        Provider.
     * @param array            $submission_data Form data.
     * @param array            $settings        Provider settings.
     * @param string           $form_identifier Form identifier.
     * @param bool             $is_required     Whether the provider is required.
     * @return array{result: array, error: string|null}
     */
    private function run_now(AbstractProvider $provider, array $submission_data, array $settings, string $form_identifier, bool $is_required): array
    {
        try {
            $success = $provider->process_submission($submission_data, $settings, $form_identifier);

            return array(
                'result' => array(
                    'success'  => $success,
                    'provider' => $provider->get_title(),
                    'required' => $is_required,
                ),
                'error'  => $success ? null : $this->failure_message($provider->get_title()),
            );
        } catch (\Throwable $e) {
            // An \Error message can carry server paths: log it, do not show it.
            $message = $e instanceof \Exception ? $e->getMessage() : '';
            Debug::log('Streamery Forms Handler: provider "' . $provider->get_slug() . '" threw ' . get_class($e) . ': ' . $e->getMessage());

            return array(
                'result' => array(
                    'success'  => false,
                    'error'    => $message,
                    'required' => $is_required,
                ),
                'error'  => '' === $message
                    ? $this->failure_message($provider->get_title())
                    : sprintf(
                        /* translators: 1: provider title, 2: error message. */
                        __('Error in Provider "%1$s": %2$s', 'streamery-forms'),
                        $provider->get_title(),
                        $message
                    ),
            );
        }
    }

    /**
     * Error shown when a provider reports a failure without a message.
     *
     * @param string $provider_title Provider title.
     * @return string
     */
    private function failure_message(string $provider_title): string
    {
        return sprintf(
            /* translators: %s: provider title. */
            __('Provider "%s" could not process the submission.', 'streamery-forms'),
            $provider_title
        );
    }

    /**
     * Data of the submit request that a background delivery no longer has
     * (concept section 3). Feed settings are deliberately not captured: they
     * are read at the time of each attempt.
     *
     * @param array  $config          Form config.
     * @param array  $overrides       Provider overrides of the form.
     * @param int    $post_id         Post the form lives on.
     * @param string $form_identifier Form identifier.
     * @param array  $recipient       Recipient picked by the page (Core\Recipients), if any.
     * @return array
     */
    public function capture_context(array $config, array $overrides, int $post_id, string $form_identifier, array $recipient = array()): array
    {
        $form_settings = is_array($config['settings'] ?? null) ? $config['settings'] : array();
        $store_ip      = ! isset($form_settings['privacy']['store_ip']) || (bool) $form_settings['privacy']['store_ip'];

        $referer = wp_get_referer();

        $context = array(
            'submitted_at' => gmdate('c'),
            'user_id'      => get_current_user_id(),
            'locale'       => determine_locale(),
            'page_url'     => $referer ? esc_url_raw($referer) : '',
            'wp_post_id'   => $post_id,
            'form_title'   => (string) ($config['form_title'] ?? $form_identifier),
            'overrides'    => $overrides,
        );

        // GDPR: the IP is only kept if the form allows storing it.
        if ($store_ip) {
            $context['ip'] = AbstractProvider::detect_client_ip();
        }

        // Kept with the delivery, so a later attempt sends to the recipient
        // of the submission even if the list has changed since.
        if (! empty($recipient['email'])) {
            $context['recipient'] = array(
                'ref'   => (string) ($recipient['ref'] ?? ''),
                'label' => (string) ($recipient['label'] ?? ''),
                'email' => (string) $recipient['email'],
            );
        }

        /**
         * Filters the submit-time context stored with each delivery.
         *
         * @param array  $context         Context.
         * @param string $form_identifier Form identifier.
         * @param array  $config          Form config.
         */
        return apply_filters('streamery-forms/delivery/context', $context, $form_identifier, $config);
    }

    /**
     * Context of one background feed: the submission's context plus what the
     * provider wants to fix at submit time (see
     * AbstractProvider::capture_delivery_context()).
     *
     * @param array  $item            Feed, provider and override.
     * @param array  $context         Submit-time context.
     * @param array  $config          Form config.
     * @param int    $post_id         Post the form lives on.
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @return array
     */
    private function capture_feed_context(array $item, array $context, array $config, int $post_id, array $submission_data, string $form_identifier): array
    {
        $provider = $item['provider'];
        $feed     = $item['feed'];

        try {
            $settings = $this->build_settings($provider, $feed, $item['override'], $config, $post_id, (int) $feed->id, $form_identifier);
            $settings['_submission_meta'] = $context;

            return $provider->capture_delivery_context($context, $settings, $submission_data, $form_identifier);
        } catch (\Throwable $e) {
            Debug::log('Streamery Forms Handler: could not capture the delivery context of feed ' . (int) $feed->id . ': ' . $e->getMessage());
            return $context;
        }
    }

    /**
     * Settings of a feed that runs in the request, plus the recipient the
     * page picked (background deliveries read it from their context).
     *
     * @param array $settings  Settings from build_settings().
     * @param array $recipient Recipient (Core\Recipients), if any.
     * @return array
     */
    private function with_request_context(array $settings, array $recipient): array
    {
        if (! empty($recipient['email'])) {
            $settings['_recipient'] = $recipient;
        }

        $referer = wp_get_referer();
        $settings['_page_url'] = $referer ? esc_url_raw($referer) : '';

        return $settings;
    }

    /**
     * Inserts a delivery row.
     *
     * @param int    $entry_id Entry ID.
     * @param object $feed     Feed row.
     * @param array  $context  Submit-time context.
     * @param string $status   pending or skipped.
     * @return int Delivery ID, 0 on failure.
     */
    private function create_delivery(int $entry_id, $feed, array $context, string $status): int
    {
        $now = Worker::format_time(time());

        $values = array(
            'entry_id'        => $entry_id,
            'feed_id'         => (int) $feed->id,
            'provider_type'   => (string) $feed->provider_type,
            'action_type'     => isset($feed->action_type) ? (string) $feed->action_type : null,
            'feed_name'       => (string) ($feed->name ?? ''),
            'status'          => $status,
            'attempts'        => 0,
            'context'         => $context,
            'date_created'    => $now,
        );

        if (Deliveries::STATUS_SKIPPED === $status) {
            $values['skip_reason']    = 'conditional_not_met';
            $values['date_completed'] = $now;
        } else {
            $values['next_attempt_at'] = $now;
        }

        try {
            $delivery = Deliveries::create($values);
            return $delivery ? (int) $delivery->id : 0;
        } catch (\Throwable $e) {
            Debug::log('Streamery Forms Handler: could not record delivery for feed ' . (int) $feed->id . ': ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Loads the feed rows for a set of IDs, preserving the resolved order.
     *
     * @param array<int> $feed_ids Ordered feed IDs.
     * @return array
     */
    private function load_feeds(array $feed_ids): array
    {
        try {
            $rows = Providers::whereIn('id', $feed_ids)
                ->where('is_active', true)
                ->get();
        } catch (\Exception $e) {
            Debug::log('Streamery Forms Handler: failed to load provider feeds: ' . $e->getMessage());
            return array();
        }

        $by_id = array();
        foreach ($rows as $row) {
            $by_id[(int) $row->id] = $row;
        }

        $ordered = array();
        foreach ($feed_ids as $id) {
            if (isset($by_id[(int) $id])) {
                $ordered[] = $by_id[(int) $id];
            }
        }

        return $ordered;
    }

    /**
     * Merges a feed's stored settings with the form-level overrides the
     * provider actually permits, plus the internal context keys providers
     * need (feed id for delivery logging, post id and title for payloads).
     *
     * @param \StreameryForms\Providers\AbstractProvider $provider        Provider instance.
     * @param object                                $feed            Feed row.
     * @param array                                 $override        Form-level override for this feed.
     * @param array                                 $config          Form config.
     * @param int                                   $post_id         Post the form lives on.
     * @param int                                   $feed_id         Feed ID.
     * @param string                                $form_identifier Form identifier.
     * @return array
     */
    public function build_settings($provider, $feed, array $override, array $config, int $post_id, int $feed_id, string $form_identifier): array
    {
        $settings = is_array($feed->settings) ? $feed->settings : array();

        // Only settings the provider marked allow_form_override can be changed
        // per form, and each is sanitized against its declared type.
        if (! empty($override['settings']) && is_array($override['settings'])) {
            $allowed = $provider->filter_form_settings_overrides($override['settings']);
            $settings = array_merge($settings, $allowed);
        }

        // The form block's own mailboxId maps onto the database provider's
        // mailbox_id setting, which is how existing forms keep working.
        if ($provider->get_slug() === 'database' && ! empty($config['mailbox_id'])) {
            $settings['mailbox_id'] = absint($config['mailbox_id']);
        }

        if (empty($settings['mailbox_id']) && $provider->get_slug() === 'database') {
            $settings['mailbox_id'] = $this->get_default_mailbox_id();
        }

        $settings['_form_use_provider_layout'] = isset($override['use_provider_layout'])
            ? (bool) $override['use_provider_layout']
            : true;
        $settings['_form_content'] = isset($override['content']) ? (string) $override['content'] : '';

        $settings['_feed_id']       = $feed_id;
        $settings['_form_title']    = (string) ($config['form_title'] ?? $form_identifier);
        $settings['wp_post_id']     = $post_id;
        $settings['_form_settings'] = is_array($config['settings'] ?? null) ? $config['settings'] : array();

        return $settings;
    }

    /**
     * Builds the response array, attaching debug data when enabled.
     *
     * @param array  $submission_data Form data.
     * @param string $form_identifier Form identifier.
     * @param array  $results         Per-provider results.
     * @param array  $errors          Collected errors.
     * @param bool   $success         Overall success.
     * @return array
     */
    private function compile(array $submission_data, string $form_identifier, array $results, array $errors, bool $success): array
    {
        $response = array(
            'success' => $success,
            'errors'  => $errors,
            'results' => $results,
        );

        if (Debug::is_enabled()) {
            $response['debug'] = Debug::collect_debug_data(
                $submission_data,
                $form_identifier,
                $results,
                $errors
            );
        }

        return $response;
    }

    /**
     * Gets the default mailbox ID.
     *
     * @return int The mailbox ID (default: 1)
     */
    private function get_default_mailbox_id(): int
    {
        $default_mailbox = Mailboxes::where('is_default', true)->first();

        if ($default_mailbox) {
            return (int) $default_mailbox->id;
        }

        // Fallback: First mailbox or ID 1
        $first_mailbox = Mailboxes::orderBy('id', 'ASC')->first();
        return $first_mailbox ? (int) $first_mailbox->id : 1;
    }
}
