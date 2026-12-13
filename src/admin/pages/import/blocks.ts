/**
 * Turns the block tree from the Gravity Forms converter into post content.
 *
 * The form blocks are static: their saved HTML has to be exactly what the
 * editor writes. So instead of building HTML on the server, the import page
 * loads the real block types and uses createBlock + serialize, then parses
 * the result again to make sure every block is valid.
 */

export type BlockNode = {
	name: string;
	attributes?: Record<string, unknown>;
	innerBlocks?: BlockNode[];
};

type WpBlocks = {
	createBlock: (name: string, attributes?: Record<string, unknown>, innerBlocks?: unknown[]) => any;
	serialize: (blocks: unknown[]) => string;
	parse: (content: string) => any[];
	getBlockType: (name: string) => unknown;
};

function wpBlocks(): WpBlocks {
	const blocks = (window as any).wp?.blocks as WpBlocks | undefined;
	if (!blocks?.createBlock) {
		throw new Error('The block editor scripts are not loaded on this page.');
	}
	return blocks;
}

/** Names of block types used in the tree that are not registered. */
export function missingBlockTypes(nodes: BlockNode[]): string[] {
	const blocks = wpBlocks();
	const missing = new Set<string>();
	const walk = (list: BlockNode[]) => {
		for (const node of list) {
			if (!blocks.getBlockType(node.name)) missing.add(node.name);
			walk(node.innerBlocks ?? []);
		}
	};
	walk(nodes);
	return [...missing];
}

/** Serializes the tree and checks that it parses back without invalid blocks. */
export function serializeTree(nodes: BlockNode[]): { content: string; invalid: string[] } {
	const blocks = wpBlocks();
	const missing = missingBlockTypes(nodes);
	if (missing.length) {
		throw new Error(`Block types not available: ${missing.join(', ')}`);
	}

	const build = (node: BlockNode): any =>
		blocks.createBlock(node.name, node.attributes ?? {}, (node.innerBlocks ?? []).map(build));

	const content = blocks.serialize(nodes.map(build));

	const invalid: string[] = [];
	const check = (list: any[]) => {
		for (const block of list) {
			if (block.isValid === false) invalid.push(block.name);
			check(block.innerBlocks ?? []);
		}
	};
	check(blocks.parse(content));

	return { content, invalid };
}
