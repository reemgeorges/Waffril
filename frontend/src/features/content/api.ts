import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { z } from 'zod';
import { http, PUBLIC_QUERY } from '@/app/api';
import { isApiError } from '@/shared/api/errors';

/** E60 `GET content/terms` (public). 404 = not published yet. */
export const termsSchema = z.object({
  page: z.object({
    key: z.string().optional(),
    title: z.string(),
    body: z.string(),
    version: z.number().optional(),
    published_at: z.string().nullable().optional(),
  }),
});

/** E61 `GET content/faqs` (public). */
export const faqsSchema = z.object({
  faqs: z.array(z.object({ id: z.number(), question: z.string(), answer: z.string() })),
});

export type Terms = z.infer<typeof termsSchema>['page'];
export type Faq = z.infer<typeof faqsSchema>['faqs'][number];

export function useTerms() {
  const { i18n } = useTranslation();
  return useQuery({
    queryKey: [PUBLIC_QUERY, 'content', 'terms', i18n.language],
    queryFn: async ({ signal }): Promise<Terms | null> => {
      try {
        return termsSchema.parse(await http.get('content/terms', { signal })).page;
      } catch (error) {
        if (isApiError(error) && error.status === 404) return null;
        throw error;
      }
    },
  });
}

export function useFaqs() {
  const { i18n } = useTranslation();
  return useQuery({
    queryKey: [PUBLIC_QUERY, 'content', 'faqs', i18n.language],
    queryFn: async ({ signal }) => faqsSchema.parse(await http.get('content/faqs', { signal })).faqs,
  });
}

/** `GET content/media-credits` (public): author, licence and source of each catalogue photo. */
export const mediaCreditsSchema = z.object({
  credits: z.array(
    z.object({
      image_url: z.string(),
      kind: z.string().nullable(),
      depiction: z.string().nullable(),
      subject: z.string().nullable(),
      title: z.string().nullable(),
      author: z.string().nullable(),
      license: z.string().nullable(),
      license_url: z.string().nullable(),
      source_url: z.string().nullable(),
      permission: z.string().nullable(),
    }),
  ),
});

export type MediaCredit = z.infer<typeof mediaCreditsSchema>['credits'][number];

export function useMediaCredits() {
  return useQuery({
    queryKey: [PUBLIC_QUERY, 'content', 'media-credits'],
    queryFn: async ({ signal }) =>
      mediaCreditsSchema.parse(await http.get('content/media-credits', { signal })).credits,
  });
}
