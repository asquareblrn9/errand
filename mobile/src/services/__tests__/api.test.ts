import axios, { type AxiosAdapter } from 'axios';

const store: Record<string, string> = {};
jest.mock('expo-secure-store', () => ({
  getItemAsync: jest.fn(async (k: string) => store[k] ?? null),
  setItemAsync: jest.fn(async (k: string, v: string) => { store[k] = v; }),
  deleteItemAsync: jest.fn(async (k: string) => { delete store[k]; }),
}));

// eslint-disable-next-line import/first
import api, { setSessionExpiredHandler } from '../api';

function respond(status: number, data: unknown = {}): AxiosAdapter {
  return async (config) => {
    if (status >= 400) {
      const err: any = new Error(`HTTP ${status}`);
      err.config = config;
      err.response = { status, data, config, headers: {}, statusText: '' };
      throw err;
    }
    return { status, data, config, headers: {}, statusText: '' };
  };
}

describe('api refresh', () => {
  let expired: jest.Mock;

  beforeEach(() => {
    for (const k of Object.keys(store)) delete store[k];
    store.auth_token = 'old-access';
    store.refresh_token = 'refresh-1';
    expired = jest.fn();
    setSessionExpiredHandler(expired);
    jest.restoreAllMocks();
  });

  it('refreshes once and retries the request with the new token', async () => {
    const seen: (string | undefined)[] = [];
    api.defaults.adapter = async (config) => {
      const auth = (config.headers as any)?.Authorization as string | undefined;
      seen.push(auth);
      return auth === 'Bearer new-access'
        ? respond(200, { ok: true })(config)
        : respond(401)(config);
    };
    const post = jest.spyOn(axios, 'post').mockResolvedValue({
      data: { data: { token: 'new-access', refresh_token: 'refresh-2' } },
    });

    const res = await api.get('/me');

    expect(res.data).toEqual({ ok: true });
    expect(post).toHaveBeenCalledTimes(1);
    expect(store.refresh_token).toBe('refresh-2');
    expect(seen).toEqual(['Bearer old-access', 'Bearer new-access']);
    expect(expired).not.toHaveBeenCalled();
  });

  it('signs out when the server rejects the refresh token', async () => {
    api.defaults.adapter = respond(401);
    jest.spyOn(axios, 'post').mockRejectedValue({ response: { status: 401 } });

    await expect(api.get('/me')).rejects.toMatchObject({ response: { status: 401 } });
    expect(expired).toHaveBeenCalledTimes(1);
    expect(store.auth_token).toBeUndefined();
    expect(store.refresh_token).toBeUndefined();
  });

  it('keeps the session when the refresh fails for network reasons', async () => {
    api.defaults.adapter = respond(401);
    jest.spyOn(axios, 'post').mockRejectedValue(new Error('Network Error'));

    await expect(api.get('/me')).rejects.toBeTruthy();
    expect(expired).not.toHaveBeenCalled();
    expect(store.refresh_token).toBe('refresh-1');
  });

  it('does not try to refresh after a failed login', async () => {
    api.defaults.adapter = respond(401, { message: 'The provided credentials are incorrect.' });
    const post = jest.spyOn(axios, 'post');

    await expect(api.post('/auth/login', {})).rejects.toBeTruthy();
    expect(post).not.toHaveBeenCalled();
  });
});
