/**
 * Laravel envelope `{data, status, error, statusCode}` (handoff 04 §1.2).
 * - success when `status` is true, 1 or "1";
 * - when HTTP is 200 the body's `statusCode` is the real status;
 * - `error` is a localized human message; callers branch on endpoint + status and,
 *   where one status has several meanings, on the optional `error_code`; never on text.
 */
export type FieldErrors = Readonly<Record<string, readonly string[]>>;

export type ParsedEnvelope<T> =
  | { readonly ok: true; readonly data: T; readonly status: number }
  | {
      readonly ok: false;
      readonly status: number;
      readonly message: string | null;
      /** Stable machine-readable reason of some business errors (e.g. `account_closed`). */
      readonly code: string | null;
      readonly fieldErrors: FieldErrors | null;
    };

export function isSuccessFlag(value: unknown): boolean {
  return value === true || value === 1 || value === '1';
}

function fieldErrors(value: unknown): FieldErrors | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const out: Record<string, string[]> = {};
  for (const [field, messages] of Object.entries(value as Record<string, unknown>)) {
    const list = (Array.isArray(messages) ? messages : [messages]).filter((m): m is string => typeof m === 'string');
    if (list.length) out[field] = list;
  }
  return Object.keys(out).length ? out : null;
}

export function parseEnvelope<T = unknown>(httpStatus: number, body: unknown): ParsedEnvelope<T> {
  const obj = body && typeof body === 'object' && !Array.isArray(body) ? (body as Record<string, unknown>) : null;
  const bodyCode = typeof obj?.statusCode === 'number' ? obj.statusCode : null;
  const success = obj !== null && isSuccessFlag(obj.status);
  const status = httpStatus === 200 && bodyCode !== null && !success ? bodyCode : httpStatus;

  if (success && status >= 200 && status < 300) {
    return { ok: true, data: obj.data as T, status };
  }
  const message = typeof obj?.error === 'string' && obj.error.trim() ? obj.error : null;
  return {
    ok: false,
    // A non-JSON 200 or `status:false` without a code is still a failure.
    status: status >= 200 && status < 300 ? 500 : status,
    message,
    code: typeof obj?.error_code === 'string' && obj.error_code ? obj.error_code : null,
    fieldErrors: fieldErrors(obj?.errors),
  };
}
