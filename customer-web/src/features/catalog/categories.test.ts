import type { ProductCategory } from '@/shared/api/types';
import { fixtures } from '@/test/fixtures';
import { nestSections, rootOf } from './categories';

const tree = fixtures.productCategories.categories as ProductCategory[];

describe('nestSections', () => {
  it('nests branch sections under parents the branch also lists, keeping branch names and order', () => {
    const sections = nestSections(fixtures.branch.branch.product_categories, tree);
    expect(sections).toEqual([
      {
        id: 1,
        name: 'Food',
        children: [
          { id: 2, name: 'Grills' },
          { id: 4, name: 'Sandwiches' },
        ],
      },
      { id: 7, name: 'Dairy', children: [] },
      { id: 8, name: 'Beverages', children: [] },
    ]);
    expect(rootOf(sections, 4)?.id).toBe(1);
    expect(rootOf(sections, 8)?.id).toBe(8);
    expect(rootOf(sections, null)).toBeNull();
  });

  it('keeps everything flat without the tree (or for unknown ids)', () => {
    const flat = nestSections(
      [
        { id: 2, name: 'A' },
        { id: 99, name: 'B' },
      ],
      undefined,
    );
    expect(flat.map((s) => s.id)).toEqual([2, 99]);
    expect(flat.every((s) => s.children.length === 0)).toBe(true);
  });
});
