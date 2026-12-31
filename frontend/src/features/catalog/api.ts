import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import type {
  BranchDetail,
  BranchSummary,
  Favorite,
  Offer,
  Pagination,
  ProductCategory,
  ProductDetail,
  ProductSummary,
  RestaurantOffersPageData,
  Slider,
  StoreCategory,
  StorePackage,
} from '@/shared/api/types';

/** Catalog queries share a prefix so an address/currency change refetches them all. */
const C = 'catalog';

/**
 * 2026-12-20 — fair store order: one random seed per page load (a new "home session"), sent with
 * every store listing and search so pages stay stable (no duplicates or gaps) while no store is
 * permanently first. Part of the query key, so cached pages never repeat another session's order.
 */
function randomSeed(): string {
  try {
    const bytes = new Uint8Array(6);
    crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  } catch {
    return Math.random().toString(16).slice(2, 14).padEnd(12, '0');
  }
}

export const STORE_ORDER_SEED = randomSeed();

function nextPage(p: Pagination | undefined): number | undefined {
  return p && p.current_page < p.last_page ? p.current_page + 1 : undefined;
}

/** E27. */
export function useSliders() {
  return useQuery({
    queryKey: [C, 'sliders'],
    queryFn: async ({ signal }) => (await http.get<{ sliders: Slider[] }>('sliders', { signal })).sliders,
  });
}

/** E21. */
export function useStoreCategories() {
  return useQuery({
    queryKey: [C, 'store-categories'],
    staleTime: 5 * 60_000,
    queryFn: async ({ signal }) =>
      (await http.get<{ store_categories: StoreCategory[] }>('store-categories', { signal })).store_categories,
  });
}

/** E22. */
export function useProductCategories() {
  return useQuery({
    queryKey: [C, 'product-categories'],
    staleTime: 5 * 60_000,
    queryFn: async ({ signal }) =>
      (await http.get<{ categories: ProductCategory[] }>('product-categories', { signal })).categories,
  });
}

/** E23 (paginated; filter by category and text, like the app). */
export function useBranches(filters: { categoryId?: number | null; search?: string; perPage?: number }) {
  const search = filters.search?.trim() ?? '';
  return useInfiniteQuery({
    queryKey: [C, 'branches', filters.categoryId ?? null, search, filters.perPage ?? 20, STORE_ORDER_SEED],
    initialPageParam: 1,
    placeholderData: keepPreviousData,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ branches: BranchSummary[]; pagination: Pagination }>('branches', {
        signal,
        query: {
          page: pageParam,
          per_page: filters.perPage ?? 20,
          store_category_id: filters.categoryId ?? undefined,
          search: search || undefined,
          sort_seed: STORE_ORDER_SEED,
        },
      }),
    getNextPageParam: (last) => nextPage(last.pagination),
  });
}

/** E24. */
export function useBranch(branchId: number) {
  return useQuery({
    queryKey: [C, 'branch', branchId],
    queryFn: async ({ signal }) =>
      (await http.get<{ branch: BranchDetail }>(`branches/${branchId}`, { signal })).branch,
  });
}

/** E25. */
export function useBranchProducts(
  branchId: number,
  filters: { categoryId?: number | null; search?: string; perPage?: number },
) {
  const search = filters.search?.trim() ?? '';
  return useInfiniteQuery({
    queryKey: [C, 'branch-products', branchId, filters.categoryId ?? null, search, filters.perPage ?? 30],
    initialPageParam: 1,
    placeholderData: keepPreviousData,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ products: ProductSummary[]; pagination: Pagination }>(`branches/${branchId}/products`, {
        signal,
        query: {
          page: pageParam,
          per_page: filters.perPage ?? 30,
          category_id: filters.categoryId ?? undefined,
          search: search || undefined,
        },
      }),
    getNextPageParam: (last) => nextPage(last.pagination),
  });
}

/** 2026-12-23: the store packages (bundles) offered at a branch (empty on older servers' 404). */
export function useBranchPackages(branchId: number) {
  return useQuery({
    queryKey: [C, 'branch-packages', branchId],
    enabled: branchId > 0,
    queryFn: async ({ signal }) =>
      (await http.get<{ packages: StorePackage[] }>(`branches/${branchId}/packages`, { signal })).packages,
  });
}

/** 2027-01-01: one package with its description and store. */
export function useBranchPackage(branchId: number, packageId: number) {
  return useQuery({
    queryKey: [C, 'branch-package', branchId, packageId],
    enabled: branchId > 0 && packageId > 0,
    queryFn: async ({ signal }) =>
      (await http.get<{ package: StorePackage }>(`branches/${branchId}/packages/${packageId}`, { signal })).package,
  });
}

/** 2027-01-01: every restaurant's packages in the delivery city (none on an older server: 404). */
export function useRestaurantOffers(storeId: number | null) {
  return useInfiniteQuery({
    queryKey: [C, 'restaurant-offers', storeId],
    initialPageParam: 1,
    placeholderData: keepPreviousData,
    queryFn: async ({ pageParam, signal }): Promise<RestaurantOffersPageData> => {
      try {
        return await http.get<RestaurantOffersPageData>('packages', {
          signal,
          query: { page: pageParam, per_page: 20, store_id: storeId ?? undefined },
        });
      } catch (error) {
        if (!isApiError(error) || error.status !== 404) throw error;
        return { packages: [], pagination: { current_page: 1, per_page: 20, total: 0, last_page: 1 } };
      }
    },
    getNextPageParam: (last) => nextPage(last.pagination),
  });
}

/** E26. */
export function useProduct(branchId: number, productId: number) {
  return useQuery({
    queryKey: [C, 'product', branchId, productId],
    enabled: branchId > 0 && productId > 0,
    queryFn: async ({ signal }) =>
      (await http.get<{ product: ProductDetail }>(`branches/${branchId}/products/${productId}`, { signal })).product,
  });
}

/** E31 (client never calls below 2 characters; trimmed and capped at 60). */
export function useSearch(q: string) {
  const term = q.trim().slice(0, 60);
  return useQuery({
    queryKey: [C, 'search', term],
    enabled: term.length >= 2,
    placeholderData: keepPreviousData,
    queryFn: ({ signal }) =>
      http.get<{ branches: BranchSummary[]; products: ProductSummary[] }>('search', {
        signal,
        query: { q: term, sort_seed: STORE_ORDER_SEED },
      }),
  });
}

/** E32. */
export function useOffers() {
  return useQuery({
    queryKey: [C, 'offers'],
    queryFn: async ({ signal }) => (await http.get<{ offers: Offer[] }>('offers', { signal })).offers,
  });
}

export const FAVORITES_KEY = [C, 'favorites'] as const;

/** E28. There is no `is_favorite` on products: favorite state is derived from this list. */
export function useFavorites() {
  return useQuery({
    queryKey: FAVORITES_KEY,
    queryFn: async ({ signal }) => (await http.get<{ favorites: Favorite[] }>('favorites', { signal })).favorites,
  });
}

/** E29 / E30, optimistic. */
export function useToggleFavorite() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ product, favorite }: { product: Favorite; favorite: boolean }) =>
      favorite
        ? http.post<null>(`products/${product.id}/favorite`)
        : http.delete<null>(`products/${product.id}/favorite`),
    onMutate: async ({ product, favorite }) => {
      await queryClient.cancelQueries({ queryKey: FAVORITES_KEY });
      const previous = queryClient.getQueryData<Favorite[]>(FAVORITES_KEY);
      queryClient.setQueryData<Favorite[]>(FAVORITES_KEY, (list = []) =>
        favorite ? [...list.filter((f) => f.id !== product.id), product] : list.filter((f) => f.id !== product.id),
      );
      return { previous };
    },
    onError: (_error, _vars, context) => {
      if (context?.previous) queryClient.setQueryData(FAVORITES_KEY, context.previous);
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: FAVORITES_KEY }),
  });
}
