import { clsx, type ClassValue } from "clsx"
import { twMerge } from "tailwind-merge"

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs))
}

export const getFormClasses = (attributes: any) => {
  return cn(
    'streamery-forms-form',
    attributes.successView && 'streamery-forms-form--success-view'
  )
}

export const getFieldClasses = (attributes: any) => {
  return cn(
    'streamery-forms-field',
    attributes.type && `streamery-forms-field-type--${attributes.type.toLowerCase()}`,
    attributes.required && 'streamery-forms-field--required',
    attributes.hideLabel && 'streamery-forms-field--label-hidden',
    attributes.mode && `streamery-forms-field--datetime-mode-${attributes.mode}`,
    attributes.range === true && 'streamery-forms-field--range'
  )
}

/**
 * Submission data minus internal metadata. Keys starting with "_" (e.g.
 * _primary_mail_field) are bookkeeping written by the frontend, not fields.
 */
export const visibleEntryFields = (data: Record<string, unknown> | null | undefined) =>
  Object.entries(data || {}).filter(([key]) => !key.startsWith('_'))

/** Field label for display: "checkboxes[]" -> "Checkboxes". */
export const formatFieldLabel = (key: string) => {
  const name = key.replace(/\[\]$/, '')
  return name.charAt(0).toUpperCase() + name.slice(1)
}

type FileLike = { url?: unknown; name?: unknown; original_name?: unknown }

const isFileObject = (value: unknown): value is FileLike =>
  typeof value === 'object' && value !== null && !Array.isArray(value) &&
  'url' in value && 'name' in value

/** True for an uploaded-file entry value: an array of {url, name, ...} objects. */
export const isFileArray = (value: unknown): value is FileLike[] =>
  Array.isArray(value) && value.length > 0 && value.every(isFileObject)

const fileName = (file: FileLike) => String(file.original_name || file.name || '')

/**
 * Plain-text rendering of an entry value. File uploads become their file
 * names; other arrays are comma-joined; objects never print "[object Object]".
 */
export const entryValueToText = (value: unknown): string => {
  if (value === null || value === undefined) return ''
  if (isFileObject(value)) return fileName(value)
  if (Array.isArray(value)) {
    return value.map(entryValueToText).filter(Boolean).join(', ')
  }
  if (typeof value === 'object') return JSON.stringify(value)
  return String(value)
}
