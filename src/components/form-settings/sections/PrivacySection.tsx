/**
 * Privacy section: IP storage opt-out and an automatic retention period.
 *
 * Both are enforced server-side -- see Providers\Database (IP) and
 * Core\Retention (the daily purge job). An empty retention period uses the
 * global setting (Settings > General).
 */
import { useEffect, useState } from '@wordpress/element';
import { ToggleControl, TextControl, Notice } from '@wordpress/components';
import { __ } from '@/lib/i18n';
import { apiGet } from '@/lib/api';
import { type FormSettings } from '@/blockTypes/form';

type Props = {
	formSettings: FormSettings;
	setFormSettings: <K extends keyof FormSettings>(
		group: K,
		value: Partial<NonNullable<FormSettings[K]>>
	) => void;
};

/** Global retention period; null while unknown (e.g. no permission). */
function useGlobalRetention() {
	const [days, setDays] = useState<number | null>(null);
	const [suggested, setSuggested] = useState(365);

	useEffect(() => {
		let active = true;
		apiGet<{ days: number; suggested: number }>('/settings/entry-retention')
			.then((response) => {
				if (active) {
					setDays(typeof response.days === 'number' ? response.days : null);
					if (response.suggested) {
						setSuggested(response.suggested);
					}
				}
			})
			.catch(() => undefined);
		return () => {
			active = false;
		};
	}, []);

	return { days, suggested };
}

export function PrivacySection({ formSettings, setFormSettings }: Props) {
	const privacy = formSettings.privacy || {};
	const storeIp = privacy.storeIp !== false;
	const ownDays = typeof privacy.retentionDays === 'number' ? privacy.retentionDays : null;
	const global = useGlobalRetention();
	const effective = ownDays !== null ? ownDays : global.days;

	const globalText =
		global.days === null
			? __('retentionGlobalUnknown', 'the global setting')
			: global.days === 0
				? __('retentionForever', 'keep forever')
				: __('retentionDaysValue', '%s days').replace('%s', String(global.days));

	return (
		<>
			<h3 className="streamery-forms-form-settings__section-title">
				{__('formSettingsPrivacy', 'Privacy')}
			</h3>
			<p className="streamery-forms-form-settings__section-description">
				{__(
					'formSettingsPrivacyDescription',
					'Controls what is kept about each submission, and for how long.'
				)}
			</p>

			<div className="streamery-forms-form-settings__field">
				<ToggleControl
					label={__('storeIpAddress', "Store the submitter's IP address")}
					help={__(
						'storeIpAddressHelp',
						'Stored alongside the entry for spam analysis. Turn off if your privacy policy does not cover it.'
					)}
					checked={storeIp}
					onChange={(value) => setFormSettings('privacy', { storeIp: value })}
					__nextHasNoMarginBottom={true}
				/>
			</div>

			<div className="streamery-forms-form-settings__field">
				<TextControl
					label={__('retentionDays', 'Delete entries after (days)')}
					type="number"
					min={0}
					value={ownDays === null ? '' : String(ownDays)}
					placeholder={global.days !== null ? String(global.days) : ''}
					onChange={(value) => {
						if (value.trim() === '') {
							setFormSettings('privacy', { retentionDays: undefined });
							return;
						}
						const parsed = parseInt(value, 10);
						setFormSettings('privacy', { retentionDays: isNaN(parsed) || parsed < 0 ? 0 : parsed });
					}}
					help={__(
						'retentionDaysFormHelp',
						'Empty uses the global setting (currently: %1$s). 0 keeps entries forever. Otherwise a daily job permanently deletes entries of this form, with their deliveries, once they are older than this. Suggested: %2$d days.'
					)
						.replace('%1$s', globalText)
						.replace('%2$d', String(global.suggested))}
					__next40pxDefaultSize={true}
					__nextHasNoMarginBottom={true}
				/>
			</div>

			{effective !== null && effective > 0 && (
				<Notice status="warning" isDismissible={false}>
					{__(
						'retentionWarning',
						'Deletion is permanent and cannot be undone. Make sure anything you need is exported or forwarded to another provider.'
					)}
				</Notice>
			)}
		</>
	);
}
