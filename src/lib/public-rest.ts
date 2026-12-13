/**
 * Headers for the public (frontend) REST calls: submit, upload, select options.
 *
 * PHP only prints a wp_rest nonce for logged-in users. Logged-out visitors
 * get an empty string, and then no X-WP-Nonce header may be sent at all:
 * WordPress rejects a present but invalid (or empty) nonce with
 * rest_cookie_invalid_nonce, even on public routes.
 */
export function getPublicRestNonce(): string {
	const nonce = (window as Window & { streamery_forms?: { nonce?: string } }).streamery_forms?.nonce;
	return typeof nonce === 'string' ? nonce : '';
}

export function getPublicRestHeaders(): Record<string, string> {
	const nonce = getPublicRestNonce();
	return nonce ? { 'X-WP-Nonce': nonce } : {};
}

/**
 * True when WordPress refused the request because the nonce was no longer
 * valid, e.g. a page served from a full-page cache or a tab left open for a
 * day. The request can then be retried without the nonce.
 */
export function isStaleNonceError(status: number, body: unknown): boolean {
	return (
		status === 403 &&
		!!body &&
		typeof body === 'object' &&
		(body as { code?: unknown }).code === 'rest_cookie_invalid_nonce'
	);
}
