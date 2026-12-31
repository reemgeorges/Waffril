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

/** 2026-12-24 (phase 5): `GET content/privacy` (public). 404 = not published yet. Same shape as the terms. */
export function usePrivacy() {
  const { i18n } = useTranslation();
  return useQuery({
    queryKey: [PUBLIC_QUERY, 'content', 'privacy', i18n.language],
    queryFn: async ({ signal }): Promise<Terms | null> => {
      try {
        return termsSchema.parse(await http.get('content/privacy', { signal })).page;
      } catch (error) {
        if (isApiError(error) && error.status === 404) return null;
        throw error;
      }
    },
  });
}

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

/**
 * 2026-12-20 — `GET auth/support` (public): every ACTIVE support number in the admins' order
 * (label, WhatsApp flag, server-built wa.me link), plus the support e-mail. Nothing is invented:
 * the block is hidden when nothing is configured.
 */
export const supportSchema = z.object({
  support_phone: z.string().nullable(),
  support_whatsapp: z.string().nullable(),
  support_email: z.string().nullable().optional(),
  company: z
    .object({
      head_office_location: z.string().nullable().optional(),
      commercial_registration_details: z.string().nullable().optional(),
    })
    .nullable()
    .optional(),
  support_phones: z
    .array(
      z.object({
        phone: z.string(),
        label: z.string().nullable(),
        is_whatsapp: z.boolean(),
        whatsapp_url: z.string().nullable(),
      }),
    )
    .optional(),
});

export type SupportContacts = z.infer<typeof supportSchema>;

export function useSupportContacts() {
  const { i18n } = useTranslation();
  return useQuery({
    queryKey: [PUBLIC_QUERY, 'support', i18n.language],
    queryFn: async ({ signal }) => supportSchema.parse(await http.get('auth/support', { signal })),
    staleTime: 5 * 60_000,
  });
}

/** Phone list for the API's legacy shape (single phone / WhatsApp) when the list is absent. */
export function supportNumbers(data: SupportContacts) {
  if (data.support_phones && data.support_phones.length > 0) return data.support_phones;
  const rows: NonNullable<SupportContacts['support_phones']> = [];
  if (data.support_phone)
    rows.push({
      phone: data.support_phone,
      label: null,
      is_whatsapp: data.support_phone === data.support_whatsapp,
      whatsapp_url: null,
    });
  if (data.support_whatsapp && data.support_whatsapp !== data.support_phone) {
    rows.push({ phone: data.support_whatsapp, label: null, is_whatsapp: true, whatsapp_url: null });
  }
  return rows;
}
