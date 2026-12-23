import type { NextConfig } from "next";
import { PHASE_PRODUCTION_BUILD } from "next/constants";

const isDev = process.env.NODE_ENV === "development";

function origin(url: string | undefined): string | null {
  try {
    return url ? new URL(url).origin : null;
  } catch {
    return null;
  }
}

const apiOrigin = origin(process.env.NEXT_PUBLIC_API_BASE_URL) ?? "http://localhost:8000";
// Error reports go straight to the Sentry ingest host in the DSN
const sentryOrigin = origin(process.env.NEXT_PUBLIC_SENTRY_DSN);

// Third parties the app actually loads:
// - Google Identity Services (sign-in): accounts.google.com
// - Google Maps JS + Places (LocationPicker): maps.googleapis.com / maps.gstatic.com
// Card checkout is a full-page redirect, so it needs no CSP entry.
// 'unsafe-inline' for scripts: pages are statically rendered, so per-request
// nonces aren't possible (see Next's CSP guide); every other directive still
// applies, and frame-ancestors blocks clickjacking.
const csp = [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""} https://accounts.google.com https://maps.googleapis.com`,
  "style-src 'self' 'unsafe-inline' https://accounts.google.com https://fonts.googleapis.com",
  // Avatars, KYC and dispute evidence come from object storage / CDN
  "img-src 'self' data: blob: https:",
  "font-src 'self' data: https://fonts.gstatic.com",
  `connect-src 'self' ${apiOrigin} https://accounts.google.com https://maps.googleapis.com https://*.googleapis.com${sentryOrigin ? ` ${sentryOrigin}` : ""}`,
  "frame-src https://accounts.google.com",
  "worker-src 'self' blob:",
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  "frame-ancestors 'none'",
  ...(isDev ? [] : ["upgrade-insecure-requests"]),
].join("; ");

const securityHeaders = [
  {
    // CSP_REPORT_ONLY=true ships the policy without enforcing it (to
    // check a new third party without breaking pages).
    key: process.env.CSP_REPORT_ONLY === "true" ? "Content-Security-Policy-Report-Only" : "Content-Security-Policy",
    value: csp,
  },
  { key: "Strict-Transport-Security", value: "max-age=63072000; includeSubDomains; preload" },
  { key: "X-Content-Type-Options", value: "nosniff" },
  { key: "X-Frame-Options", value: "DENY" },
  { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
  // Camera: KYC selfie capture; geolocation: location picker
  { key: "Permissions-Policy", value: "camera=(self), geolocation=(self), microphone=(), payment=(), usb=()" },
  // Google sign-in popups need to talk back to the opener
  { key: "Cross-Origin-Opener-Policy", value: "same-origin-allow-popups" },
];

export default function config(phase: string): NextConfig {
  // A production build without the API URL would silently ship an app that
  // calls http://localhost:8000 — fail the build instead.
  if (phase === PHASE_PRODUCTION_BUILD && !process.env.NEXT_PUBLIC_API_BASE_URL) {
    throw new Error(
      "NEXT_PUBLIC_API_BASE_URL is not set. Set it (e.g. https://api.olujise.ng/api/v1) in the build environment.",
    );
  }

  return {
    turbopack: {
      root: __dirname,
    },
    poweredByHeader: false,
    async headers() {
      return [{ source: "/:path*", headers: securityHeaders }];
    },
  };
}
