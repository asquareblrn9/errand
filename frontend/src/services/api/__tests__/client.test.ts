import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import axios from "axios";
import MockAdapter from "axios-mock-adapter";

const API = "http://localhost:8000/api/v1";

async function load() {
  vi.resetModules();
  const session = await import("@/lib/session");
  const { apiClient } = await import("@/services/api/client");
  return { session, apiClient };
}

describe("apiClient 401 handling", () => {
  let refreshMock: MockAdapter;
  let assign: ReturnType<typeof vi.fn>;
  const originalLocation = window.location;

  beforeEach(() => {
    localStorage.clear();
    refreshMock = new MockAdapter(axios);
    assign = vi.fn();
    Object.defineProperty(window, "location", {
      configurable: true,
      value: { ...originalLocation, pathname: "/wallet", search: "?tab=1", protocol: "http:", assign },
    });
  });

  afterEach(() => {
    refreshMock.restore();
    Object.defineProperty(window, "location", { configurable: true, value: originalLocation });
  });

  it("refreshes once and retries the request with the new token", async () => {
    const { session, apiClient } = await load();
    session.setSession("old", "r1");
    const api = new MockAdapter(apiClient);
    api.onGet("/me").replyOnce(401).onGet("/me").reply(200, { data: { id: "u1" } });
    refreshMock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "new", refresh_token: "r2" } });

    const res = await apiClient.get("/me");

    expect(res.data.data.id).toBe("u1");
    expect(api.history.get[1].headers?.Authorization).toBe("Bearer new");
    expect(refreshMock.history.post).toHaveLength(1);
  });

  it("parallel 401s trigger a single refresh", async () => {
    const { session, apiClient } = await load();
    session.setSession("old", "r1");
    const api = new MockAdapter(apiClient);
    api.onGet("/a").replyOnce(401).onGet("/a").reply(200, {});
    api.onGet("/b").replyOnce(401).onGet("/b").reply(200, {});
    refreshMock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "new", refresh_token: "r2" } });

    await Promise.all([apiClient.get("/a"), apiClient.get("/b")]);

    expect(refreshMock.history.post).toHaveLength(1);
  });

  it("does not loop when the retried request is still unauthorised", async () => {
    const { session, apiClient } = await load();
    session.setSession("old", "r1");
    const api = new MockAdapter(apiClient);
    api.onGet("/me").reply(401);
    refreshMock.onPost(`${API}/auth/refresh`).reply(200, { data: { token: "new", refresh_token: "r2" } });

    await expect(apiClient.get("/me")).rejects.toBeTruthy();
    expect(api.history.get).toHaveLength(2);
    expect(refreshMock.history.post).toHaveLength(1);
  });

  it("ends the session and goes to login, keeping the current page", async () => {
    const { session, apiClient } = await load();
    session.setSession("old", "r1");
    const api = new MockAdapter(apiClient);
    api.onGet("/me").reply(401);
    refreshMock.onPost(`${API}/auth/refresh`).reply(401);

    await expect(apiClient.get("/me")).rejects.toBeTruthy();

    expect(localStorage.getItem("auth_token")).toBeNull();
    expect(assign).toHaveBeenCalledWith(`/login?redirect=${encodeURIComponent("/wallet?tab=1")}`);
  });

  it("keeps the session when the refresh call can't reach the API", async () => {
    const { session, apiClient } = await load();
    session.setSession("old", "r1");
    const api = new MockAdapter(apiClient);
    api.onGet("/me").reply(401);
    refreshMock.onPost(`${API}/auth/refresh`).networkError();

    await expect(apiClient.get("/me")).rejects.toBeTruthy();

    expect(localStorage.getItem("refresh_token")).toBe("r1");
    expect(assign).not.toHaveBeenCalled();
  });

  it("never refresh-retries a failed login", async () => {
    const { apiClient } = await load();
    const api = new MockAdapter(apiClient);
    api.onPost("/auth/login").reply(401, { message: "bad" });

    await expect(apiClient.post("/auth/login", {})).rejects.toBeTruthy();
    expect(refreshMock.history.post).toHaveLength(0);
  });
});
