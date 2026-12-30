/**
 * Extension points for add-ons in the block editor (wp.hooks).
 *
 * The filters run when a form is edited, not when this file loads, so an
 * add-on's editor script may be enqueued before or after ours.
 */
import { applyFilters } from '@wordpress/hooks';

export type FormContainer = 'form' | 'step';

const FIELD_BLOCKS = [
	'streamery-forms/input',
	'streamery-forms/select',
	'streamery-forms/textarea',
	'streamery-forms/checkbox',
	'streamery-forms/radio',
	'streamery-forms/date-time',
	'streamery-forms/slider',
	'streamery-forms/file',
];

/** Built-in entries plus valid additions; add-ons cannot remove built-in blocks. */
function withAdditions(base: string[], filtered: unknown): string[] {
	const added = Array.isArray(filtered) ? filtered.filter((name) => typeof name === 'string' && name !== '') : [];
	return Array.from(new Set([...base, ...added]));
}

/** Blocks that may be inserted directly into a form or a step. */
export function getAllowedBlocks(base: string[], container: FormContainer): string[] {
	return withAdditions(base, applyFilters('streamery-forms.allowedBlocks', [...base], container));
}

/**
 * Blocks that submit a value under their "name" attribute. Counterpart of the
 * PHP filter streamery-forms/field_blocks.
 */
export function getFieldBlockNames(): string[] {
	return withAdditions(FIELD_BLOCKS, applyFilters('streamery-forms.fieldBlocks', [...FIELD_BLOCKS]));
}
