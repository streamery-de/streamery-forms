/**
 * Per-form setting of an e-mail feed: Reply-To from one of the form's fields.
 *
 * Recipient mode and CC are deliberately not editable per form: block
 * attributes are written by post authors, and those must not be able to
 * redirect or copy a feed's notifications. They are shown read-only. The
 * server enforces the same (see Providers\Email::filter_form_settings_overrides).
 */
import { SelectControl } from '@wordpress/components';
import { __ } from '@/lib/i18n';
import { type FormFieldOption } from '@/hooks/useFormFieldList';

const INHERIT = '__inherit';

type Props = {
	fields: FormFieldOption[];
	/** Settings of the feed itself (shown as the inherited value). */
	feedSettings: Record<string, unknown>;
	/** The form's override settings of this feed. */
	value: Record<string, unknown>;
	onChange: (value: Record<string, unknown>) => void;
};

export function EmailHeadersEditor({ fields, feedSettings, value, onChange }: Props) {
	const settings = value || {};
	const has = (key: string) => Object.prototype.hasOwnProperty.call(settings, key);

	const setReplyTo = (next: string) => {
		const updated = { ...settings };
		if (next === INHERIT) {
			delete updated.reply_to;
		} else {
			updated.reply_to = next;
		}
		onChange(updated);
	};

	const modeLabels: Record<string, string> = {
		ignore: __('recipientModeIgnore', 'Ignore'),
		replace: __('recipientModeReplace', 'Send to it instead of the address of the provider'),
		add: __('recipientModeAdd', 'Send to it in addition'),
	};
	const feedMode = String(feedSettings?.recipient_mode || 'ignore');
	const feedReplyTo = String(feedSettings?.reply_to || '');
	const feedCc = String(feedSettings?.cc || '');

	const replyToOptions = [
		{
			value: INHERIT,
			label: `${__('asInProvider', 'As in the provider')}${feedReplyTo ? ` (${feedReplyTo})` : ''}`,
		},
		{ value: '', label: __('noReplyTo', 'No Reply-To') },
		{ value: '{form_primary_mail}', label: __('primaryMailField', 'Primary e-mail field') },
		...fields.map((f) => ({ value: `{${f.name}}`, label: f.label || f.name })),
	];
	const current = has('reply_to') ? String(settings.reply_to ?? '') : INHERIT;
	const replyToValue = replyToOptions.some((o) => o.value === current) ? current : INHERIT;

	return (
		<div className="streamery-forms-form-settings__email-headers" style={{ marginTop: 12, display: 'grid', gap: 8 }}>
			<SelectControl
				label={__('replyTo', 'Reply-To')}
				help={__(
					'replyToHelp',
					'Replies to the notification go to this address. Left out if the field is empty or not a valid address.'
				)}
				value={replyToValue}
				options={replyToOptions}
				onChange={setReplyTo}
				__next40pxDefaultSize={true}
				__nextHasNoMarginBottom={true}
			/>
			<p className="streamery-forms-form-settings__section-description">
				{__('recipientModeFeedOnly', 'Recipient chosen by the page: %1$s. CC: %2$s. Set in the provider (Settings > Providers).')
					.replace('%1$s', modeLabels[feedMode] || feedMode)
					.replace('%2$s', feedCc || '—')}
			</p>
		</div>
	);
}
