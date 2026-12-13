/**
 * Per-form settings of an e-mail feed: what to do with the recipient the
 * page picks, Reply-To and CC.
 *
 * Every value is optional: a setting left on "As in the provider" is removed
 * from the override, so the feed's own value applies. The server only keeps
 * keys the provider marks allow_form_override and validates each address
 * when the mail is built (see Providers\Email).
 */
import { SelectControl, TextControl } from '@wordpress/components';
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

	const set = (key: string, next: string) => {
		const updated = { ...settings };
		if (next === INHERIT) {
			delete updated[key];
		} else {
			updated[key] = next;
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

	const has = (key: string) => Object.prototype.hasOwnProperty.call(settings, key);

	const replyToOptions = [
		{
			value: INHERIT,
			label: `${__('asInProvider', 'As in the provider')}${feedReplyTo ? ` (${feedReplyTo})` : ''}`,
		},
		{ value: '', label: __('noReplyTo', 'No Reply-To') },
		{ value: '{form_primary_mail}', label: __('primaryMailField', 'Primary e-mail field') },
		...fields.map((f) => ({ value: `{${f.name}}`, label: f.label || f.name })),
	];
	const replyToValue = has('reply_to') ? String(settings.reply_to ?? '') : INHERIT;
	// A value typed in the provider settings that is not one of the fields.
	if (has('reply_to') && !replyToOptions.some((o) => o.value === replyToValue)) {
		replyToOptions.push({ value: replyToValue, label: replyToValue });
	}

	return (
		<div className="streamery-forms-form-settings__email-headers" style={{ marginTop: 12, display: 'grid', gap: 12 }}>
			<SelectControl
				label={__('recipientMode', 'Recipient chosen by the page')}
				help={__(
					'recipientModeHelp',
					'What this notification does with the recipient picked under "Recipient". Keep "Ignore" for confirmations to the submitter.'
				)}
				value={has('recipient_mode') ? String(settings.recipient_mode) : INHERIT}
				options={[
					{
						value: INHERIT,
						label: `${__('asInProvider', 'As in the provider')} (${modeLabels[feedMode] || feedMode})`,
					},
					{ value: 'ignore', label: modeLabels.ignore },
					{ value: 'replace', label: modeLabels.replace },
					{ value: 'add', label: modeLabels.add },
				]}
				onChange={(next) => set('recipient_mode', next)}
				__next40pxDefaultSize={true}
				__nextHasNoMarginBottom={true}
			/>
			<SelectControl
				label={__('replyTo', 'Reply-To')}
				help={__(
					'replyToHelp',
					'Replies to the notification go to this address. Left out if the field is empty or not a valid address.'
				)}
				value={replyToValue}
				options={replyToOptions}
				onChange={(next) => set('reply_to', next)}
				__next40pxDefaultSize={true}
				__nextHasNoMarginBottom={true}
			/>
			<TextControl
				label={__('ccAddresses', 'CC')}
				help={__(
					'ccAddressesHelp',
					'Copies, separated by commas (up to 10). Placeholders such as {field} are allowed. Leave empty to use the provider setting.'
				)}
				value={has('cc') ? String(settings.cc ?? '') : ''}
				placeholder={feedCc}
				onChange={(next) => set('cc', next.trim() === '' ? INHERIT : next)}
				__next40pxDefaultSize={true}
				__nextHasNoMarginBottom={true}
			/>
		</div>
	);
}
