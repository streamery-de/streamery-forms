/**
 * Add-ons for Streamery Forms, localized by \StreameryForms\Admin\Addons.
 * The list ships with the plugin; nothing is loaded from another server.
 */
export interface Addon {
	slug: string;
	name: string;
	description: string;
	url: string;
	state: "available" | "inactive" | "active";
	version: string;
	open: string;
}

export function getAddons(): Addon[] {
	const addons = (window as any).streameryForms?.addons;

	return Array.isArray(addons) ? addons : [];
}
