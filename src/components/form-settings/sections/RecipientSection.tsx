/**
 * Recipient section: picks an entry of the server-side recipient list for
 * this form, e.g. the contact person of the page.
 *
 * Only the reference is stored in the block. When the page is rendered the
 * server signs it for this form (Core\Recipients); on submit the address is
 * looked up again on the server. Themes can choose the entry per page with
 * the filter streamery-forms/form/recipient_ref.
 */
import { Notice, SelectControl } from '@wordpress/components';
import { __ } from '@/lib/i18n';
import { type FormAttributes } from '@/blockTypes/form';
import { useRecipientChoices } from '@/hooks/useRecipientChoices';

type Props = {
	attributes: FormAttributes;
	setAttributes: (next: Partial<FormAttributes>) => void;
};

export function RecipientSection({ attributes, setAttributes }: Props) {
	const { choices, loading, error } = useRecipientChoices(attributes.formId || '');
	const current = attributes.recipientRef || '';
	const known = choices.some((c) => c.ref === current);

	const options = [
		{ value: '', label: __('recipientNone', 'None (addresses of the e-mail providers)') },
		...choices.map((c) => ({ value: c.ref, label: c.email ? `${c.label} <${c.email}>` : c.label })),
	];
	if (current && !known && !loading) {
		options.push({ value: current, label: `${current} (${__('recipientMissing', 'no longer in the list')})` });
	}

	return (
		<>
			<h3 className="streamery-forms-form-settings__section-title">{__('formSettingsRecipient', 'Recipient')}</h3>
			<p className="streamery-forms-form-settings__section-description">
				{__(
					'formSettingsRecipientDescription',
					'Send the notifications of this form to a recipient from the list under Settings > Recipients, e.g. the contact person of this page. Visitors cannot change it.'
				)}
			</p>

			{error && (
				<Notice status="error" isDismissible={false}>
					{error}
				</Notice>
			)}

			<div className="streamery-forms-form-settings__field">
				<SelectControl
					label={__('recipient', 'Recipient')}
					value={current}
					options={options}
					disabled={loading}
					onChange={(recipientRef) => setAttributes({ recipientRef })}
					help={__(
						'recipientHelp',
						'Only used by e-mail providers whose option "Recipient chosen by the page" is not "Ignore" (Settings > Providers).'
					)}
					__next40pxDefaultSize={true}
					__nextHasNoMarginBottom={true}
				/>
			</div>

			{!loading && choices.length === 0 && (
				<p className="streamery-forms-form-settings__section-description">
					{__('recipientListEmpty', 'The recipient list is empty. Add recipients under Settings > Recipients.')}
				</p>
			)}

			<p className="streamery-forms-form-settings__section-description">
				{__(
					'recipientThemeHint',
					'Themes can pick the recipient per page with the filter streamery-forms/form/recipient_ref.'
				)}
			</p>
		</>
	);
}
