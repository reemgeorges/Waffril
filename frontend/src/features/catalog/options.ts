import type { OptionGroup } from '@/shared/api/types';

/**
 * Client mirror of the option rules (handoff 02 F22). The server stays the
 * authority: an invalid choice comes back as a 422 or a cart `issue`.
 * Selection = group id -> selected option ids.
 */
export type Selection = Readonly<Record<number, readonly number[]>>;

const available = (g: OptionGroup) => g.options.filter((o) => o.is_available !== false);

/** Required single-choice groups start with their first available option. */
export function initialSelection(groups: readonly OptionGroup[]): Selection {
  const out: Record<number, number[]> = {};
  for (const g of groups) {
    const first = available(g)[0];
    out[g.id] = g.max_select === 1 && g.min_select >= 1 && first ? [first.id] : [];
  }
  return out;
}

export function toggleOption(selection: Selection, group: OptionGroup, optionId: number): Selection {
  const option = group.options.find((o) => o.id === optionId);
  if (!option || option.is_available === false) return selection;
  const current = selection[group.id] ?? [];
  const selected = current.includes(optionId);
  let next: readonly number[];
  if (group.max_select === 1) {
    // Radio; an optional single group can be un-selected.
    next = selected ? (group.min_select >= 1 ? current : []) : [optionId];
  } else if (selected) {
    next = current.filter((id) => id !== optionId);
  } else if (current.length >= Math.max(1, group.max_select)) {
    return selection; // at the limit
  } else {
    next = [...current, optionId];
  }
  return { ...selection, [group.id]: next };
}

/** The first group below its minimum, or null when the product can be added. */
export function firstUnmetGroup(groups: readonly OptionGroup[], selection: Selection): OptionGroup | null {
  return groups.find((g) => (selection[g.id]?.length ?? 0) < g.min_select) ?? null;
}

/** Cart payload: one of each selected option (as the app sends). */
export function toCartOptions(selection: Selection): { id: number; quantity: number }[] {
  return Object.values(selection).flatMap((ids) => ids.map((id) => ({ id, quantity: 1 })));
}
