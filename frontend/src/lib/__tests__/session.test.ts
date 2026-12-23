import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import axios from "axios";
import MockAdapter from "axios-mock-adapter";

const API = "http://localhost:8000/api/v1";

async function loadSession() {
  vi.resetModules();
  return import("@/lib/session");
}

function clearCookies() {
  document.cookie.split("; ").forEach((c) => {
    const name = c.split("=")[0];
    if (name) document.cookie = `${name}=; path=/; max-age=0`;
  });
}

describe("session (localStorage mode)", () => {
  let mock: MockAdapter;

  beforeEach(() => {
    localStorage.clear();
    clearCookies();
    mock = new MockAdapter(axios);
  });

  afterEach(() => {
    mock.restore();
    vi.unstubAllEnvs();
  });

  it("setSession stores tokens and only a flag in the cookie", async () => {
    const s = await loadSession();
    s.setSession("access-1", "refresh-1");

    expect(localStorage.getItem("auth_token")).toBe("access-1");
    expect(localStorage.getItem("refresh_token")).toBe("refresh-1");
    expect(document.cookie).toContain("olujise_session=1");
    expect(document.cookie).not.toContain("access-1");
    expect(s.hasSessionHint()).toBe(true);
  });

  it("concurrent refreshes share a single API call", async () => {
    const s = await loadSession();
    s.setSession("old", "r1");
    mock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "new", refresh_token: "r2" } });

    const results = await Promise.all([s.refreshSession("old"), s.refreshSession("old"), s.refreshSession("old")]);

    expect(results).toEqual(["new", "new", "new"]);
    expect(mock.history.post).toHaveLength(1);
    expect(JSON.parse(mock.history.post[0].data)).toEqual({ refresh_token: "r1" });
    expect(localStorage.getItem("refresh_token")).toBe("r2");
  });

  it("a rejected refresh resolves null for every waiter instead of hanging", async () => {
    const s = await loadSession();
    s.setSession("old", "r1");
    mock.onPost(`${API}/auth/refresh`).reply(401, { message: "expired" });

    const results = await Promise.all([s.refreshSession("old"), s.refreshSession("old")]);

    expect(results).toEqual([null, null]);
  });

  it("a network error throws so callers keep the session", async () => {
    const s = await loadSession();
    s.setSession("old", "r1");
    mock.onPost(`${API}/auth/refresh`).networkError();

    await expect(s.refreshSession("old")).rejects.toBeTruthy();
    expect(localStorage.getItem("refresh_token")).toBe("r1");
  });

  it("uses a token another tab already refreshed instead of rotating again", async () => {
    const s = await loadSession();
    s.setSession("old", "r1");
    // Another tab wrote a newer token to shared storage
    localStorage.setItem("auth_token", "from-other-tab");

    await expect(s.refreshSession("old")).resolves.toBe("from-other-tab");
    expect(mock.history.post).toHaveLength(0);
  });

  it("clearSession wipes storage, cookies and notifies listeners", async () => {
    const s = await loadSession();
    document.cookie = "auth_token=legacy-raw-token; path=/";
    s.setSession("a", "r");
    const listener = vi.fn();
    s.onSessionCleared(listener);

    s.clearSession();

    expect(localStorage.getItem("auth_token")).toBeNull();
    expect(localStorage.getItem("refresh_token")).toBeNull();
    expect(document.cookie).not.toContain("olujise_session=1");
    expect(document.cookie).not.toContain("legacy-raw-token");
    expect(listener).toHaveBeenCalledOnce();
    expect(s.hasSessionHint()).toBe(false);
  });
});

describe("session (cookie mode)", () => {
  let mock: MockAdapter;

  beforeEach(() => {
    localStorage.clear();
    clearCookies();
    mock = new MockAdapter(axios);
    vi.stubEnv("NEXT_PUBLIC_AUTH_COOKIE_MODE", "true");
  });

  afterEach(() => {
    mock.restore();
    vi.unstubAllEnvs();
  });

  it("keeps the access token in memory and refreshes via the HttpOnly cookie", async () => {
    const s = await loadSession();
    s.setSession("access-1", undefined);
    expect(localStorage.getItem("auth_token")).toBeNull();
    expect(s.getAccessToken()).toBe("access-1");

    mock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "access-2" } });
    await expect(s.refreshSession("access-1")).resolves.toBe("access-2");

    const req = mock.history.post[0];
    expect(req.withCredentials).toBe(true);
    expect(req.headers?.["X-Auth-Transport"]).toBe("cookie");
    expect(JSON.parse(req.data)).toEqual({});
    expect(localStorage.getItem("refresh_token")).toBeNull();
  });

  it("migrates a refresh token left by the legacy mode, then deletes it", async () => {
    localStorage.setItem("refresh_token", "legacy-r");
    const s = await loadSession();
    mock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "access-2" } });

    await expect(s.refreshSession(null)).resolves.toBe("access-2");

    expect(JSON.parse(mock.history.post[0].data)).toEqual({ refresh_token: "legacy-r" });
    expect(localStorage.getItem("refresh_token")).toBeNull();
  });
});
