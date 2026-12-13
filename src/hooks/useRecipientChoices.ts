import { useEffect, useState } from 'react';
import { apiGet } from '../lib/api';

/** email is only sent to users who may manage the settings. */
export type RecipientChoice = { ref: string; label: string; email?: string };

/**
 * Recipients a form may pick (settings list plus entries added by themes via
 * the streamery-forms/email/recipient_choices filter).
 */
export function useRecipientChoices(formIdentifier = '') {
	const [choices, setChoices] = useState<RecipientChoice[]>([]);
	const [loading, setLoading] = useState(true);
	const [error, setError] = useState<string | null>(null);

	useEffect(() => {
		let active = true;
		setLoading(true);
		apiGet<{ choices: RecipientChoice[] }>(
			formIdentifier
				? `/recipients/choices?form_identifier=${encodeURIComponent(formIdentifier)}`
				: '/recipients/choices'
		)
			.then((response) => {
				if (active) {
					setChoices(Array.isArray(response.choices) ? response.choices : []);
					setError(null);
				}
			})
			.catch((err: Error) => active && setError(err.message))
			.finally(() => active && setLoading(false));

		return () => {
			active = false;
		};
	}, [formIdentifier]);

	return { choices, loading, error };
}
