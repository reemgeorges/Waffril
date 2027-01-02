import type { OptionGroup } from '@/shared/api/types';

/**
 * Client mirror of the option rules (handoff 02 F22). The server stays the
 * authority: an invalid choice comes back as a 422 or a cart `issue`.
 * Selection = group id -> selected option ids.
 */
export type Selection = Readonly<Record<number, readonly number[]>>;

/** Optional extras: none, some or all of them, each once. The group's own limits do not apply. */
export const isAddonGroup = (g: OptionGroup) => g.kind === 'addon';

/** One of several (a size, a bread): shown as radio buttons. */
export const isSingleChoice = (g: OptionGroup) => !isAddonGroup(g) && g.max_select === 1;

const minimum = (g: OptionGroup) => (isAddonGroup(g) ? 0 : g.min_select);

const available = (g: OptionGroup) => g.options.filter((o) => o.is_available !== false);

/** Required single-choice groups start with their first available option. */
export function initialSelection(groups: readonly OptionGroup[]): Selection {
  const out: Record<number, number[]> = {};
  for (const g of groups) {
    const first = available(g)[0];
    out[g.id] = isSingleChoice(g) && minimum(g) >= 1 && first ? [first.id] : [];
  }
  return out;
}

export function toggleOption(selection: Selection, group: OptionGroup, optionId: number): Selection {
  const option = group.options.find((o) => o.id === optionId);
  if (!option || option.is_available === false) return selection;
  const current = selection[group.id] ?? [];
  const selected = current.includes(optionId);
  let next: readonly number[];
  if (isSingleChoice(group)) {
    // Radio; an optional single group can be un-selected.
    next = selected ? (minimum(group) >= 1 ? current : []) : [optionId];
  } else if (selected) {
    next = current.filter((id) => id !== optionId);
  } else if (!isAddonGroup(group) && current.length >= Math.max(1, group.max_select)) {
    return selection; // at the limit
  } else {
    next = [...current, optionId];
  }
  return { ...selection, [group.id]: next };
}

/** The first group below its minimum, or null when the product can be added. */
export function firstUnmetGroup(groups: readonly OptionGroup[], selection: Selection): OptionGroup | null {
  return groups.find((g) => (selection[g.id]?.length ?? 0) < minimum(g)) ?? null;
}

/** How many of one option (option id -> count); missing = 1. */
export type OptionQuantities = Readonly<Record<number, number>>;

/** The most of one option the store allows, within what the API accepts (`options.*.quantity` 1–50); an add-on is taken once. */
export function optionLimit(group: OptionGroup, option: { max_quantity?: number }): number {
  if (isAddonGroup(group)) return 1;
  return Math.min(Math.max(option.max_quantity ?? 1, 1), 50);
}

/** Cart payload: every selected option with its count. */
export function toCartOptions(
  selection: Selection,
  quantities: OptionQuantities = {},
): { id: number; quantity: number }[] {
  return Object.values(selection).flatMap((ids) => ids.map((id) => ({ id, quantity: quantities[id] ?? 1 })));
}
