import { parseEnvelope } from './envelope';
import { ApiError } from './errors';
import { createHttpClient } from './http';

const json = (body: unknown, status = 200, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });

describe('parseEnvelope (handoff 04 §1.2)', () => {
  it.each([true, 1, '1'])('accepts status %j as success', (status) => {
    expect(parseEnvelope(200, { data: { a: 1 }, status, error: null, statusCode: 200 })).toEqual({
      ok: true,
      data: { a: 1 },
      status: 200,
    });
  });

  it('uses body.statusCode when HTTP is 200 and status is false', () => {
    const r = parseEnvelope(200, { data: null, status: false, error: 'مغلق', statusCode: 409 });
    expect(r).toEqual({ ok: false, status: 409, message: 'مغلق', code: null, fieldErrors: null });
  });

  it.each([false, 0, '0'])('treats status %j as failure', (status) => {
    expect(parseEnvelope(200, { data: null, status, error: 'x' }).ok).toBe(false);
  });

  it('keeps 422 field errors', () => {
    const r = parseEnvelope(422, { data: null, status: false, error: 'invalid', errors: { phone: ['bad phone'] } });
    expect(r.ok === false && r.fieldErrors).toEqual({ phone: ['bad phone'] });
  });

  it('treats a non-JSON body as a failure', () => {
    expect(parseEnvelope(409, { data: null, status: false, error: 'x', error_code: 'account_closed' })).toMatchObject({
      code: 'account_closed',
    });
    expect(parseEnvelope(200, null)).toEqual({ ok: false, status: 500, message: null, code: null, fieldErrors: null });
    expect(parseEnvelope(502, null).ok).toBe(false);
  });
});

describe('createHttpClient', () => {
  function client(response: Response | Error, extra: Partial<Parameters<typeof createHttpClient>[0]> = {}) {
    const calls: { url: string; init: RequestInit }[] = [];
    const fetchMock = vi.fn(async (url: RequestInfo | URL, init?: RequestInit) => {
      calls.push({ url: String(url), init: init ?? {} });
      if (response instanceof Error) throw response;
      return response;
    });
    const api = createHttpClient({
      fetch: fetchMock as unknown as typeof fetch,
      getLanguage: () => 'ar',
      getCsrfToken: () => 'csrf123',
      ...extra,
    });
    return { api, calls };
  }

  it('calls same-origin customer paths with language and no Authorization header', async () => {
    const { api, calls } = client(json({ data: { faqs: [] }, status: true, error: null, statusCode: 200 }));
    await expect(api.get('content/faqs', { query: { page: 2, per_page: 20, unread: undefined } })).resolves.toEqual({
      faqs: [],
    });
    expect(calls[0]!.url).toBe('/api/v1/customer/content/faqs?page=2&per_page=20');
    const headers = calls[0]!.init.headers as Record<string, string>;
    expect(headers['Accept-Language']).toBe('ar');
    expect(headers.Authorization).toBeUndefined();
    expect(headers['X-CSRF-Token']).toBeUndefined(); // safe method
    expect(calls[0]!.init.credentials).toBe('same-origin');
  });

  it('adds the CSRF header and Idempotency-Key on unsafe requests', async () => {
    const { api, calls } = client(json({ data: {}, status: true, error: null, statusCode: 200 }));
    await api.post('carts/1/checkout', { address_id: 3 }, { idempotencyKey: 'key-1' });
    const headers = calls[0]!.init.headers as Record<string, string>;
    expect(headers['X-CSRF-Token']).toBe('csrf123');
    expect(headers['Idempotency-Key']).toBe('key-1');
    expect(calls[0]!.init.body).toBe('{"address_id":3}');
  });

  it('maps 401 to unauthorized and notifies the session', async () => {
    const onUnauthorized = vi.fn();
    const { api } = client(json({ data: null, status: false, error: 'x', statusCode: 401 }, 401), {
      onUnauthorized,
    });
    await expect(api.get('me')).rejects.toMatchObject({ kind: 'unauthorized', status: 401 });
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it.each([
    [400, undefined, 'validation'],
    [422, { phone: ['x'] }, 'validation'],
    [422, undefined, 'business'],
    [409, undefined, 'business'],
    [503, undefined, 'business'],
    [500, undefined, 'server'],
    [403, undefined, 'forbidden'],
  ])('maps %i (errors=%j) to %s', async (status, errors, kind) => {
    const { api } = client(json({ data: null, status: false, error: 'msg', errors }, status));
    await expect(api.get('me')).rejects.toMatchObject({ kind, status, serverMessage: 'msg' });
  });

  it('reads Retry-After on 429', async () => {
    const { api } = client(json({ data: null, status: false, error: 'slow' }, 429, { 'retry-after': '30' }));
    const err = await api.post('auth/otp/request', { phone: '+963912345678' }).catch((e: unknown) => e);
    expect(err).toBeInstanceOf(ApiError);
    expect((err as ApiError).retryAfter).toBe(30);
  });

  it('maps fetch failures to network errors', async () => {
    const { api } = client(new TypeError('Failed to fetch'));
    await expect(api.get('content/faqs')).rejects.toMatchObject({ kind: 'network', status: null });
  });

  it('refuses absolute or traversal paths', async () => {
    const { api } = client(json({}));
    expect(() => api.get('/api/v1/admin')).toThrow(TypeError);
    expect(() => api.get('https://evil.example/x')).toThrow(TypeError);
    expect(() => api.get('orders/../admin')).toThrow(TypeError);
  });
});
