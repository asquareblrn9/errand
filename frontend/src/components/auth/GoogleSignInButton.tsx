"use client";

import { GoogleLogin } from "@react-oauth/google";
import { postLoginPath } from "@/lib/config";
import { getApiErrorMessage } from "@/lib/error-handler";
import { useAuthStore } from "@/store/authStore";
import { useRouter } from "next/navigation";
import { useState } from "react";

interface GoogleSignInButtonProps {
  mode: "login" | "register";
  /** Called when the account has 2FA on; the page then asks for the code. */
  onRequires2FA?: (tempToken: string) => void;
}

function GoogleButton({ mode, onRequires2FA }: GoogleSignInButtonProps) {
  const googleLogin = useAuthStore((s) => s.googleLogin);
  const router = useRouter();
  const [error, setError] = useState("");

  return (
    <div className="flex flex-col items-center gap-2">
      {/* The button (not useGoogleLogin's token flow) returns the ID token the API verifies */}
      <GoogleLogin
        text={mode === "register" ? "signup_with" : "signin_with"}
        width={320}
        onSuccess={async ({ credential }) => {
          setError("");
          if (!credential) {
            setError("Google sign-in failed. Please try again.");
            return;
          }
          try {
            const result = await googleLogin(credential);
            if (result?.requires_2fa) {
              if (onRequires2FA) onRequires2FA(result.temp_token);
              else setError("This account uses two-factor authentication. Sign in from the login page.");
              return;
            }
            router.push(postLoginPath());
          } catch (err) {
            setError(getApiErrorMessage(err, "Google sign-in failed. Please try again."));
          }
        }}
        onError={() => setError("Google sign-in was cancelled or failed.")}
      />
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

export function GoogleSignInButton(props: GoogleSignInButtonProps) {
  const clientId = process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID;

  // Don't render if Google OAuth is not configured
  if (!clientId) return null;

  return <GoogleButton {...props} />;
}
