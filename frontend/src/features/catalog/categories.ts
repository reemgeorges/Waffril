import type { IdName, ProductCategory } from '@/shared/api/types';

export interface SectionNode {
  id: number;
  name: string;
  children: IdName[];
}

/**
 * Nests a branch's flat `product_categories` (E24) using the global category
 * tree (E22): a parent whose children are also in the branch becomes one chip
 * with sub-chips. Categories missing from the tree stay top-level, and the
 * branch's own order and names are kept. Filtering still sends the chosen id
 * as `category_id` (E25), exactly as before.
 */
export function nestSections(branchCategories: IdName[], tree: ProductCategory[] | undefined): SectionNode[] {
  const parentOf = new Map<number, number>();
  const walk = (nodes: ProductCategory[], parent: number | null) => {
    for (const node of nodes) {
      if (parent !== null) parentOf.set(node.id, parent);
      if (node.children?.length) walk(node.children, node.id);
    }
  };
  walk(tree ?? [], null);

  const inBranch = new Set(branchCategories.map((c) => c.id));
  // Nearest ancestor that the branch also lists.
  const branchParent = (id: number): number | null => {
    let p = parentOf.get(id);
    while (p !== undefined) {
      if (inBranch.has(p)) return p;
      p = parentOf.get(p);
    }
    return null;
  };

  const roots: SectionNode[] = [];
  const byId = new Map<number, SectionNode>();
  for (const c of branchCategories) {
    if (branchParent(c.id) === null) {
      const node = { id: c.id, name: c.name, children: [] };
      roots.push(node);
      byId.set(c.id, node);
    }
  }
  for (const c of branchCategories) {
    const p = branchParent(c.id);
    if (p !== null) byId.get(p)?.children.push(c);
  }
  return roots;
}

/** The top-level chip that contains the selected id (itself or its parent). */
export function rootOf(sections: SectionNode[], id: number | null): SectionNode | null {
  if (id === null) return null;
  return sections.find((s) => s.id === id || s.children.some((c) => c.id === id)) ?? null;
}
