import { NextResponse, type NextRequest } from "next/server";
import { isAuthPath } from "@/lib/config";

// Route guard only. It can't validate tokens (in cookie mode the refresh
// cookie belongs to the API host), so it reads a "probably signed in" hint;
// the API is the real gate and the client handles expired sessions.
const SESSION_HINT_COOKIES = ["olujise_session", "auth_token" /* pre-migration */];

export function proxy(request: NextRequest) {
  const { pathname, search } = request.nextUrl;

  if (pathname.startsWith("/.well-known") || /\.(svg|png|jpg|jpeg|gif|ico|css|js|webp|txt|xml)$/.test(pathname)) {
    return NextResponse.next();
  }

  const signedIn = SESSION_HINT_COOKIES.some((name) => Boolean(request.cookies.get(name)?.value));

  if (isAuthPath(pathname)) {
    return signedIn ? NextResponse.redirect(new URL("/dashboard", request.url)) : NextResponse.next();
  }

  if (pathname === "/") {
    return NextResponse.next();
  }

  if (!signedIn) {
    const loginUrl = new URL("/login", request.url);
    loginUrl.searchParams.set("redirect", pathname + search);
    return NextResponse.redirect(loginUrl);
  }

  return NextResponse.next();
}

export const config = {
  matcher: [
    // Everything except Next internals, API routes and the favicon
    "/((?!api|_next/static|_next/image|favicon.ico).*)",
  ],
};
