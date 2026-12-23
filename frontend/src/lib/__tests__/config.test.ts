import { describe, expect, it } from "vitest";
import { isAuthPath, safeRedirectPath } from "@/lib/config";
import { withdrawalQuote } from "@/services/api/settings.api";

describe("safeRedirectPath", () => {
  it("allows same-origin paths", () => {
    expect(safeRedirectPath("/wallet?tab=history")).toBe("/wallet?tab=history");
  });

  it.each(["https://evil.com", "//evil.com", "/\\evil.com", "javascript:alert(1)", "", null, undefined])(
    "rejects %s",
    (value) => {
      expect(safeRedirectPath(value)).toBe("/dashboard");
    },
  );

  it("does not bounce back to auth pages", () => {
    expect(safeRedirectPath("/login")).toBe("/dashboard");
    expect(isAuthPath("/reset-password/abc")).toBe(true);
    expect(isAuthPath("/loginx")).toBe(false);
  });
});

describe("withdrawalQuote", () => {
  it("matches the API's rounding and cap", () => {
    expect(withdrawalQuote(10000, { withdrawal_fee_pct: 1.5, withdrawal_fee_cap: 200 })).toEqual({ fee: 150, net: 9850 });
    expect(withdrawalQuote(100000, { withdrawal_fee_pct: 1.5, withdrawal_fee_cap: 200 })).toEqual({ fee: 200, net: 99800 });
    expect(withdrawalQuote(1234, { withdrawal_fee_pct: 1.5, withdrawal_fee_cap: 200 })).toEqual({ fee: 18.51, net: 1215.49 });
  });
});
