=== Streamery Forms ===
Contributors: streamery
Donate link: https://ko-fi.com/streamery
Tags: forms, contact form, form builder, block editor, webhook
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Build forms directly in the block editor, collect submissions in a built-in inbox, and send them on by email or webhook.

== Description ==

Streamery Forms is a form builder for the WordPress block editor. You compose a form the same way you compose any other page — by adding blocks — and every submission is stored in an inbox inside your WordPress admin, so nothing depends on an email actually arriving.

**Building forms**

* 17 field blocks: text, email, number, textarea, select, radio, checkbox, date & time, slider, file upload, and more
* Multi-step forms with progress display and step navigation
* Conditional logic — show or hide fields based on what has been filled in
* Ready-made starter templates, or start from an empty form
* Styling through the block editor's own controls (colours, spacing, borders, typography)

**Handling submissions**

Every submission runs through a chain of providers:

* **Database** — always active. Stores the submission in the inbox before anything else runs, so a failing integration can never cost you a lead.
* **Email** — notification email with a customisable HTML template and placeholders for form values.
* **Webhook** — sends the submission to any HTTPS endpoint, with optional HMAC signing, several authentication methods, custom headers, and field mapping.

**Inbox**

* Read, search, and filter submissions
* Folders, labels, and read/unread status
* Multiple mailboxes, with each form routed to the one you choose
* Trash with restore

**Spam protection**

* Honeypot field
* CAPTCHA (FriendlyCaptcha or Google reCAPTCHA), verified on the server
* Per-IP rate limiting
* Minimum time between a form being rendered and submitted

All of these are enforced on the server. A submission cannot bypass them by talking to the REST endpoint directly.

**Privacy**

* Storing the submitter's IP address can be switched off per form
* Optional retention period per form, after which submissions are deleted automatically
* No data is sent anywhere except the providers you configure yourself

== Third-Party Services ==

Streamery Forms does not contact any external service on its own. The following are optional and only ever active once **you** configure them.

**Google reCAPTCHA** — only when you enable reCAPTCHA and enter your keys under Streamery Forms → Settings → CAPTCHA. When enabled, the reCAPTCHA script is loaded from Google on pages containing a form, and the visitor's CAPTCHA response token plus their IP address are sent to Google for verification on submit.
Service: https://www.google.com/recaptcha/
Terms: https://policies.google.com/terms
Privacy policy: https://policies.google.com/privacy

**FriendlyCaptcha** — only when you enable FriendlyCaptcha and enter your keys under Streamery Forms → Settings → CAPTCHA. The widget script is bundled with the plugin, not loaded from a third party. On pages with a CAPTCHA block it requests a puzzle from the FriendlyCaptcha API, and on submit the visitor's solution is sent to the FriendlyCaptcha API for verification.
Service: https://friendlycaptcha.com/
Terms: https://friendlycaptcha.com/legal/terms/
Privacy policy: https://friendlycaptcha.com/legal/privacy/

**Webhook provider** — only when you add a webhook feed. Submissions of the forms you assign it to are sent to the URL **you** configure. That endpoint is yours; where the data goes and how it is handled is determined entirely by the address you enter. No default endpoint exists and nothing is sent anywhere unless you set one up.

== Source Code ==

Some JavaScript and CSS in this plugin is compiled. The complete, human-readable source ships inside the plugin in the `src/` folder, together with the build configuration. Every compiled file begins with a comment naming its source folder. The same code is also public and maintained at:

https://github.com/streamery-de/streamery-forms

Compiled file → source:

* `assets/blocks/{block}/index.js`, `view.js`, `*.css` → `src/blocks/{block}/` (e.g. `assets/blocks/select/view.js` → `src/blocks/select/view.ts`), built with @wordpress/scripts (`webpack.config.js`)
* `assets/blocks/skins/default/` → `src/skins/default/`
* `assets/blocks/{number}.js` → shared, lazy-loaded chunks of the HTML email editor: currently `3024.js` from `src/components/email-template-editor/HtmlCodeEditor.tsx` and `3468.js` with the bundled CodeMirror library (see below)
* `assets/admin/dist/` → `src/admin/`, `src/components/`, `src/lib/`, `src/hooks/`, built with Vite (`vite.admin.config.js`, `tailwind.config.js`, `postcss.config.js`)
* `assets/admin/deactivate.js` and `assets/admin/deactivate.css` are not compiled

To rebuild the compiled files (Node.js 20, Composer):

1. `composer install --no-dev --optimize-autoloader`
2. `npm ci`
3. `npm run build` (runs `vite build -c vite.admin.config.js` and `wp-scripts build`)

Bundled third-party libraries (all MIT or ISC licensed; exact versions in `package-lock.json` and `vendor/composer/installed.json`):

* CodeMirror, @uiw/react-codemirror — https://github.com/codemirror/dev, https://github.com/uiwjs/react-codemirror
* friendly-challenge — https://github.com/FriendlyCaptcha/friendly-challenge
* noUiSlider — https://github.com/leongersen/noUiSlider
* dnd kit — https://github.com/clauderic/dnd-kit
* Lucide — https://github.com/lucide-icons/lucide
* Radix UI — https://github.com/radix-ui/primitives
* React Router — https://github.com/remix-run/react-router
* Recharts — https://github.com/recharts/recharts
* date-fns — https://github.com/date-fns/date-fns
* Zod — https://github.com/colinhacks/zod
* clsx — https://github.com/lukeed/clsx
* tailwind-merge — https://github.com/dcastil/tailwind-merge
* Nano Stores — https://github.com/nanostores/nanostores
* vite-for-wp (adapted in `libs/assets.php`) — https://github.com/kucrut/vite-for-wp
* wp-eloquent (Composer, in `vendor/`) — https://github.com/prappo/wp-eloquent

== Installation ==

1. Upload the plugin to `/wp-content/plugins/streamery-forms/`, or install it through Plugins → Add New.
2. Activate it through the Plugins screen.
3. Edit a page or post, add the **Form** block, and add field blocks inside it.
4. Open **Form Settings** from the block toolbar to choose a mailbox and add providers.
5. Submissions appear under **Streamery Forms → Inbox**.

== Frequently Asked Questions ==

= Do I need to configure anything before the first form works? =

No. The database provider is always active, so submissions land in the inbox as soon as you publish a form. Email and webhook delivery are optional additions.

= Where are file uploads stored? =

In `wp-content/uploads/streamery-forms/`. The directory is protected against script execution, uploads are restricted to a server-side list of allowed file types, and an upload is only ever linked to a submission through a single-use token — a submission cannot reference some other file on your site.

= Can editors manage submissions without being administrators? =

Yes. Editors can read and manage inbox entries. Settings that affect the whole site — SMTP, provider feeds, mailboxes, CAPTCHA keys — remain administrator-only.

= How can I support Streamery Forms? =

Streamery Forms is free, with no pro version and no locked features. The easiest way to help is a review here on WordPress.org or a translation on translate.wordpress.org. If you would like to support development, you can buy a coffee at [ko-fi.com/streamery](https://ko-fi.com/streamery).

The plugin shows a small support link on its settings screen and, once, after 50 collected submissions. Administrators can dismiss it, and developers can remove it entirely with `add_filter( 'streamery-forms/support_links', '__return_empty_array' );`. No request is ever made to a donation platform, and nothing is shown to site visitors.

= Are there add-ons? =

Yes. Settings > Add-ons lists them, e.g. Streamery Bookings for rentals, rooms and courses. Add-ons are separate plugins from streamery.de; everything in Streamery Forms itself stays free and unlocked. The page only links to them. Developers can hide it with `add_filter( 'streamery-forms/addons', '__return_empty_array' );`.

= What happens to my data if I delete the plugin? =

By default, nothing: your submissions, mailboxes, and providers are kept, so deleting and reinstalling does not lose anything. If you want everything removed, enable "Delete all data on uninstall" in the settings before deleting the plugin. Plugin options — including the stored SMTP password — are always removed on uninstall.

= Does the plugin work with page caching? =

Yes. Form submission does not depend on a per-page nonce that could expire in a cache; spam protection is handled by honeypot, timing, rate limiting, and CAPTCHA instead.

= Can I add my own provider? =

Yes. Provider classes are registered through the `streamery-forms/available_providers` filter, so an add-on plugin can register its own without modifying this one.

== Screenshots ==

1. A multi-step form in the block editor, with a progress bar and step navigation
2. Starter templates: begin with a ready-made form or an empty one
3. All field blocks in the block inserter
4. Field settings in the block sidebar
5. The inbox with folders, labels and submission details
6. Overview of all forms on the site
7. General plugin settings
8. Provider configuration
9. The email template editor with live preview

== Changelog ==

= 1.3.0 =
* New: Settings > Add-ons lists separate plugins that build on Streamery Forms and shows which are installed. The list ships with the plugin, nothing is requested from another server. Developers can change or hide it with the filter streamery-forms/addons.

= 1.2.0 =
* Security: A post can no longer take over the configuration of a form on another post by reusing its form ID, unless its author may edit that post.
* New: Recipient list under Settings > Recipients. A form can send its notifications to an entry of the list, chosen in the form settings or per page by the theme (filter streamery-forms/form/recipient_ref), e.g. the contact person of the page. The page only carries a signed key, never an address, so the form cannot be used to send mail to addresses of the visitor's choice.
* New: Email notifications have a Reply-To (e.g. the submitter's e-mail field) and a CC list. Both accept placeholders; every address is validated. In the provider you also set what the notification does with the recipient of the page (ignore, send to it instead, send to it in addition). A form can only change the Reply-To, and only to one of its fields.
* New: Global retention period for entries under Settings > General (suggested: 365 days). A form without its own period uses it; 0 keeps entries forever, which stays the default. Forms usage shows the period of each form.
* Privacy: Files uploaded with a submission are deleted together with the entry (retention period, personal data erasure, emptying the trash). Entries of deleted forms fall under the global retention period.
* Fix: A form with a required file upload field could not be submitted: the browser kept asking for a file after the upload. A cancelled or replaced upload is no longer attached to the form.
* Fix: Uploaded files are kept when a submission is rejected because of a field error. Before, the files were gone when the corrected form was sent again: a required file had to be uploaded once more, an optional one was missing from the entry without notice. The same applies when the entry could not be stored because of a server error. An uploaded file can still be used for one submission only, now also when two requests arrive at the same time.
* Fix: Date/time fields with a range lost the end value when the form was submitted. Start and end are now both stored, and a required range needs both. Existing forms are updated automatically.
* Fix: With SMTP enabled and a sender address set, the Reply-To and custom headers of every email of the site were removed, including emails of other plugins. They are now kept; the sender address is only used as Reply-To if an email has none.
* Fix: A site name with special characters, e.g. "A & B", appeared as "A &amp;amp; B" in the sender name and in subjects with {site_name}.
* Changed: With background sending, the recipients of a notification are fixed when the form is submitted and kept for later attempts.
* Changed: The address of an email notification may list several recipients separated by commas. A placeholder has to resolve to exactly one valid address.
* Developers: New filters streamery-forms/email/recipients, streamery-forms/email/recipient_choices and streamery-forms/form/recipient_ref, placeholders {recipient_name} and {recipient_email}, and AbstractProvider::capture_delivery_context().
* Developers: Extension points for add-ons: filters streamery-forms/field_blocks and streamery-forms/submit/validation, action streamery-forms/submission_stored, editor filters streamery-forms.allowedBlocks and streamery-forms.fieldBlocks, and the browser events streamery-forms:submitted and streamery-forms:submit-failed.

= 1.1.0 =
* New: Emails and webhooks are sent in the background. Visitors get their confirmation as soon as the entry is stored, and failed deliveries are retried automatically. Where background sending is not possible, the plugin sends during the submission as before. The delivery mode can be set under Settings.
* New: The inbox shows every delivery of an entry with its status, attempts, request and response, offers "Send again", and has a filter for failed deliveries. A summary email reports deliveries that failed for good and can be switched off.
* New: System status under Settings and in Site Health.
* Privacy: Deliveries are deleted together with their entry and are covered by the personal data export and erase tools. Request and response are removed after 30 days (0, 7, 30 or 90, configurable).
* Changed: In emails and webhooks sent after a submission, {date}, {time} and {ip_address} show the values of the submission. {ip_address} is empty if the form does not store IP addresses.
* Changed: The webhook no longer stores the last delivery in the feed settings. Webhook requests carry the headers X-Streamery-Delivery-Id and X-Streamery-Attempt.
* Developers: Third-party providers keep running during the submission until they return "async" from get_execution_mode(). New: deliver() with DeliveryContext and DeliveryResult.
* New: Import from Gravity Forms. Forms, conditional logic, notifications and confirmations are converted, embedded Gravity forms keep working and can be replaced. Under Import in the admin and via WP-CLI (wp streamery-forms import gravityforms).
* Uninstalling also removes the plugin's scheduled actions and new options. The delivery tables are removed if deleting data on uninstall is enabled.

= 1.0.14 =
* Fix: Form submissions failed with "Cookie check failed" (rest_cookie_invalid_nonce) on pages served from a full-page cache. Logged-out visitors no longer send a REST nonce, and a submit with an expired nonce is retried once without it.

= 1.0.13 =
* Fix: File upload fields showed as "[object Object]" in the inbox list preview and in reply templates. They now show the file names.
* Fix: {field} placeholders for file upload fields in notification email subjects and bodies were empty. They now resolve to the file names.
* Fix: A PHP fatal error when a form had a file upload field before, or without, an email field.
* Tested up to WordPress 7.2.

= 1.0.12 =
* New: CAPTCHA tab under Settings to enter the site key and secret for Friendly Captcha or Google reCAPTCHA v3. Only one provider can be active.
* Fix: CAPTCHA secrets were sent to the provider still encrypted, so every CAPTCHA check would have failed.
* Fix: With a CAPTCHA provider active, forms without a CAPTCHA block were rejected. Only forms with a CAPTCHA block are verified now.
* Fix: The reCAPTCHA token is refreshed every 90 seconds. It used to expire two minutes after the page loaded.
* The CAPTCHA block always uses the active provider and shows in the editor which one that is.

= 1.0.11 =
* Fix: The inbox and notification emails no longer show the internal `_primary_mail_field` entry.
* Fix: Checkbox fields are labelled "Checkboxes" instead of "Checkboxes[]" in the inbox and emails.
* Fix: The options count in the field sidebar was always in German. It is now translatable.
* Screenshots added for the WordPress.org plugin page.

= 1.0.10 =
* Fix: Default values now show in the frontend for input, textarea, radio, checkbox and date/time fields. They were written in a form browsers ignore.
* Fix: Leftover defaults from the old placeholder copy (e.g. a lone "M") are removed when a form is opened in the editor, so they don't suddenly appear as field values.

= 1.0.9 =
* New: "Default value" for select and radio fields: choose the preselected option or "No default".
* New: Checkbox fields get a checklist to preselect one or more options (not for consent checkboxes).
* New: Default value field for input and textarea fields.
* Fix: Select fields now actually preselect their default option.
* Fix: Typing a placeholder no longer copies its first letter into the field's value.

= 1.0.8 =
* Fix: Option images sit next to the text again in the default, toggle and badge styles. The skin's option layout overrode them and stacked image and text.

= 1.0.7 =
* New: The Field Value block can show the value in bold, independent of the text before and after it.
* New: "Image position" for checkbox and radio options in every style but cards: before or after the text.
* An option's description now sits under its label when the option has an image.

= 1.0.6 =
* New: "Field Value" block shows the current value of a form field live, e.g. in a heading, a summary column or the success screen. Supports typography, colors and spacing like the Site Title block.
* New: Steps can be nested anywhere inside a form, e.g. in one column next to a live summary.
* Fix: Conditional logic now reads the selected radio option and all checked boxes of a checkbox group.

= 1.0.5 =
* New: Conditional logic works on every block inside a form -- groups, headings, columns, images and more -- not just on fields.
* Fix: Fields inside a hidden group stay disabled even when their own condition is met, and required fields inside a conditional group no longer block submission when the group is hidden.

= 1.0.4 =
* New: "Image position" setting for checkbox and radio cards: top left, or centered without the check indicator (the selected card is marked by its border).
* Option images now have a fixed height and keep their aspect ratio instead of being cropped.

= 1.0.3 =
* New: Themes and plugins can register their own form skins with the `streamery-forms/skins` filter, including skins that extend another skin.
* New: Checkbox and radio options can show an image (top left on the Cards style).
* New: Checkbox and radio groups can offer a custom option where visitors type their own answer.
* New: "Hide label" toggle in the global field settings. The label stays available to screen readers.
* Fix: The checkbox block can be found in the block inserter again, and a plain checkbox group is its default.

= 1.0.2 =
* Fix: The required asterisk now shows on checkbox and radio groups.
* Fix: Checkbox groups accept multiple selections.
* Every compiled JavaScript and CSS file now starts with a comment pointing to its source.

= 1.0.1 =
* Fix: Multi-step forms now scroll back to the top of the form when moving to the next or previous step.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.3.0 =
New page Settings > Add-ons with plugins that extend Streamery Forms, starting with Streamery Bookings. No changes to existing forms.

= 1.2.0 =
Security fix for form configurations. Also fixes required file uploads, date ranges and Reply-To with SMTP.

= 1.1.0 =
Emails and webhooks are sent in the background with automatic retries, and forms can be imported from Gravity Forms. Requires WordPress 6.9.

= 1.0.14 =
Fixes form submissions failing with "Cookie check failed" on sites that use a full-page cache.

= 1.0.13 =
Fixes file upload fields in the inbox, reply templates and email placeholders, and a PHP error on forms with a file field. Tested with WordPress 7.2.

= 1.0.12 =
CAPTCHA keys can now be set under Settings → CAPTCHA. Fixes CAPTCHA verification.

= 1.0.11 =
Cleaner inbox and notification emails: internal fields are hidden and checkbox labels are fixed.

= 1.0.10 =
Default values now reach the frontend. Open and update pages with forms once so their fields are saved in the new format.

= 1.0.9 =
Default values for select, radio, checkbox, input and textarea fields. Check inputs whose placeholder was copied into the value.

= 1.0.8 =
Fixes the layout of option images next to the text.

= 1.0.7 =
Bold value option for the Field Value block and image position before/after the text for checkbox and radio options.

= 1.0.6 =
New Field Value block, nested steps, and conditional logic based on radio and checkbox fields works correctly.

= 1.0.5 =
Conditional logic for any block inside a form. Re-save existing forms that use conditional groups.

= 1.0.4 =
Centered image cards for checkbox/radio groups; option images are no longer cropped.

= 1.0.3 =
Custom skins via filter, images and a custom option for checkbox/radio groups, and a "Hide label" field setting.

= 1.0.2 =
Fixes required checkbox/radio groups and multi-select checkboxes.

= 1.0.1 =
Multi-step forms scroll back to the top of the form on step change.

= 1.0.0 =
Initial release.
