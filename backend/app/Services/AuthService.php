<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Enums\VerificationCodeType;
use App\Jobs\SendPhoneVerificationSms;
use App\Mail\PasswordResetCodeMail;
use App\Mail\VerificationCodeMail;
use App\Models\AuditLog;
use App\Models\DeviceToken;
use App\Models\RefreshToken;
use App\Models\User;
use App\Models\VerificationCode;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

/**
 * AuthService
 *
 * Central authentication service implementing:
 *  - Registration with role assignment
 *  - Email OR phone login
 *  - Refresh token rotation with theft detection
 *  - Verification code generation & validation (OTP)
 *  - Password reset
 *  - Session management
 *  - Device token management
 *
 * All operations are wrapped in database transactions where mutations
 * span multiple tables (e.g., registration creates user + assigns role +
 * creates wallet in Phase 5).
 */
class AuthService
{
    /*
    |--------------------------------------------------------------------------
    | Registration
    |--------------------------------------------------------------------------
    */

    /**
     * Register a new user and assign their Spatie role.
     *
     * @param  array{first_name: string, last_name: string, date_of_birth: string, email: string, phone: string, password: string, role: string, device_name?: string, device_type?: string}  $data
     * @return array{user: User, token: NewAccessToken, verification_code: string}
     */
    public function register(array $data): array
    {
        // Prevent admin/super_admin registration via API
        $role = UserRole::from($data['role']);
        if (in_array($role, [UserRole::Admin, UserRole::SuperAdmin], true)) {
            throw new \InvalidArgumentException('Administrator accounts cannot be created via registration.');
        }

        return DB::transaction(function () use ($data, $role): array {
            /** @var User $user */
            $user = User::create([
                'name' => trim($data['first_name'].' '.$data['last_name']),
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'date_of_birth' => $data['date_of_birth'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => $data['password'],
                'role' => $role,
                'status' => UserStatus::Active,
                'kyc_tier' => 0,
            ]);

            // Assign Spatie role (source of truth for authorization)
            $user->assignRole($data['role']);

            // Create Sanctum API token
            $tokenName = $data['device_name'] ?? ($data['device_type'] ?? 'default');
            $token = $user->createToken($tokenName, ['*']);

            // Record device token metadata on the personal_access_token
            if (isset($data['device_type'])) {
                $token->accessToken->update([
                    'device_type' => $data['device_type'],
                    'device_name' => $data['device_name'] ?? null,
                    'ip_address' => request()->ip(),
                ]);
            }

            // New accounts get a refresh token too; access tokens expire
            // (sanctum.expiration), so without one a user who takes longer
            // than that to verify their email would be signed out.
            $refreshToken = $this->issueRefreshToken($user, (string) $token->accessToken->getKey());

            // Send email verification OTP immediately on registration (queues email)
            $code = $this->sendEmailVerification($user);

            // Fire Registered event
            event(new Registered($user));

            // Audit
            AuditLog::log('user.registered', $user, $user, null, $user->toArray(), [
                'ip' => request()->ip(),
            ]);

            return [
                'user' => $user->fresh(),
                'token' => $token,
                'refresh_token' => $refreshToken,
                'verification_code' => $code,
            ];
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Login
    |--------------------------------------------------------------------------
    */

    /**
     * Authenticate a user by email or phone.
     *
     * Supports both email and phone login via the 'login' field.
     * The caller (FormRequest) determines which field to use.
     *
     * If the user has 2FA enabled, a temp token is returned instead of a full
     * session. The caller must then call completeLoginWith2FA() with the temp
     * token and a valid TOTP code to finalise authentication.
     *
     * @param  string  $login  Email or phone number
     * @param  string  $password  Plain-text password
     * @param  array{device_name?: string, device_type?: string}  $device
     * @return array{user?: User, token?: NewAccessToken, refresh_token?: RefreshToken, requires_2fa?: bool, temp_token?: string}
     *
     * @throws ValidationException
     */
    public function login(string $login, string $password, array $device = []): array
    {
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';

        /** @var User|null $user */
        $user = User::where($field, $login)->first();

        // Fail fast with generic message — don't reveal which field was wrong
        if (! $user || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        return $this->beginSession($user, $device, ['auth_field' => $field]);
    }

    /**
     * Sign in (or sign up) with a verified Google ID token payload.
     *
     * Same rules as a password login: account status is checked and 2FA is
     * enforced. An existing account is linked by email only when Google says
     * the address is verified, so nobody can claim an account through an
     * unverified Google email.
     *
     * @param  array<string, mixed>  $payload  From GoogleIdTokenVerifier::verify()
     * @return array{user?: User, token?: NewAccessToken, refresh_token?: array, requires_2fa?: bool, temp_token?: string, is_new_user: bool}
     *
     * @throws ValidationException
     */
    public function loginWithGoogle(array $payload, array $device = []): array
    {
        $googleId = (string) $payload['sub'];
        $email = strtolower((string) $payload['email']);
        $emailVerified = (bool) ($payload['email_verified'] ?? false);

        /** @var User|null $user */
        $user = User::where('google_id', $googleId)->first();
        $isNewUser = false;

        if (! $user) {
            if (! $emailVerified) {
                throw ValidationException::withMessages([
                    'id_token' => ['Your Google email address is not verified. Verify it with Google or sign in with your password.'],
                ]);
            }

            $user = User::whereRaw('lower(email) = ?', [$email])->first();

            if ($user) {
                if ($user->google_id && $user->google_id !== $googleId) {
                    throw ValidationException::withMessages([
                        'id_token' => ['This email is linked to a different Google account.'],
                    ]);
                }

                $user->update([
                    'google_id' => $googleId,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'avatar_url' => $user->avatar_url ?? ($payload['picture'] ?? null),
                ]);

                AuditLog::log('user.google_linked', $user, $user, null, null, ['ip' => request()->ip()]);
            } else {
                $isNewUser = true;
                $user = DB::transaction(function () use ($payload, $email, $googleId): User {
                    $user = User::create([
                        'name' => (string) ($payload['name'] ?? strstr($email, '@', true)),
                        'email' => $email,
                        'google_id' => $googleId,
                        'email_verified_at' => now(),
                        'avatar_url' => $payload['picture'] ?? null,
                        'password' => null,
                        'role' => UserRole::Requester,
                        'status' => UserStatus::Active,
                        'kyc_tier' => 0,
                    ]);
                    $user->assignRole('requester');

                    return $user;
                });

                AuditLog::log('user.registered', $user, $user, null, null, ['method' => 'google']);
            }
        }

        return $this->beginSession($user, $device, ['method' => 'google']) + ['is_new_user' => $isNewUser];
    }

    /**
     * After the user has proven who they are: check the account can sign in,
     * then either ask for the 2FA code or issue tokens.
     *
     * @param  array<string, mixed>  $meta  Extra audit fields
     * @return array{user?: User, token?: NewAccessToken, refresh_token?: array, requires_2fa?: bool, temp_token?: string}
     *
     * @throws ValidationException
     */
    private function beginSession(User $user, array $device, array $meta = []): array
    {
        // Check account status
        if (! $user->canLogin()) {
            throw ValidationException::withMessages([
                'login' => [
                    match ($user->status) {
                        UserStatus::Suspended => 'Your account has been suspended. Please contact support.',
                        UserStatus::Banned => 'Your account has been permanently banned.',
                        UserStatus::Deleted => 'This account has been deleted.',
                        default => 'Your account is not active.',
                    },
                ],
            ]);
        }

        // If 2FA is enabled, require a TOTP code before issuing tokens
        if ($user->two_factor_enabled) {
            $tempToken = Str::random(64);

            // Store temp token → user ID mapping in cache (10 min TTL)
            Cache::put(
                "login_2fa:{$tempToken}",
                ['user_id' => $user->id, 'device' => $device],
                now()->addMinutes(10)
            );

            AuditLog::log('user.login_2fa_required', $user, $user, null, null, $meta + [
                'ip' => request()->ip(),
            ]);

            return [
                'requires_2fa' => true,
                'temp_token' => $tempToken,
            ];
        }

        // Create Sanctum token
        $tokenName = $device['device_name'] ?? ($device['device_type'] ?? 'login');
        $token = $user->createToken($tokenName, ['*']);

        // Record device metadata
        $token->accessToken->update([
            'device_type' => $device['device_type'] ?? null,
            'device_name' => $device['device_name'] ?? null,
            'ip_address' => request()->ip(),
        ]);

        // Generate refresh token with family tracking
        $refreshToken = $this->issueRefreshToken($user, $token->accessToken->getKey());

        // Audit
        AuditLog::log('user.login', $user, $user, null, null, $meta + [
            'ip' => request()->ip(),
        ]);

        return [
            'user' => $user->fresh(),
            'token' => $token,
            'refresh_token' => $refreshToken, // ['model' => RefreshToken, 'plain_text' => string]
        ];
    }

    /**
     * Complete a 2FA-protected login by verifying the TOTP code.
     *
     * @param  string  $tempToken  The temp token returned by login()
     * @param  string  $code  6-digit TOTP code from the authenticator app
     * @return array{user: User, token: NewAccessToken, refresh_token: RefreshToken}
     *
     * @throws ValidationException
     */
    public function completeLoginWith2FA(string $tempToken, string $code): array
    {
        $cacheKey = "login_2fa:{$tempToken}";
        $cached = Cache::get($cacheKey);

        if (! $cached) {
            throw ValidationException::withMessages([
                'temp_token' => ['The login session has expired. Please log in again.'],
            ]);
        }

        /** @var User $user */
        $user = User::findOrFail($cached['user_id']);
        $device = $cached['device'] ?? [];

        // Verify the TOTP code
        if (! $user->two_factor_secret) {
            throw ValidationException::withMessages([
                'code' => ['Two-factor authentication is not properly configured.'],
            ]);
        }

        $secret = decrypt($user->two_factor_secret);
        $google2fa = new Google2FA;

        // verifyKeyNewer rejects a code from a time slot already used, so a
        // sniffed code can't be replayed within its 30-second window.
        $lastSlotKey = "2fa_last_slot:{$user->id}";
        // Old slot defaults to 0 (not null): with null the library returns
        // `true` instead of the matched slot, and the replay check never arms.
        $slot = $google2fa->verifyKeyNewer($secret, $code, (int) Cache::get($lastSlotKey, 0));

        if ($slot === false) {
            // Cap guesses per login: 5 wrong codes kill the temp token, so
            // brute-forcing the 6 digits needs a fresh password login each time.
            $attemptsKey = "login_2fa_attempts:{$tempToken}";
            $attempts = (int) Cache::increment($attemptsKey);
            if ($attempts === 1) {
                Cache::put($attemptsKey, 1, now()->addMinutes(10));
            }
            if ($attempts >= 5) {
                Cache::forget($cacheKey);
                Cache::forget($attemptsKey);

                AuditLog::log('security.2fa_attempts_exhausted', $user, $user, null, null, ['ip' => request()->ip()]);

                throw ValidationException::withMessages([
                    'temp_token' => ['Too many invalid codes. Please log in again.'],
                ]);
            }

            throw ValidationException::withMessages([
                'code' => ['Invalid verification code. Please try again.'],
            ]);
        }

        Cache::put($lastSlotKey, $slot, now()->addMinutes(5));

        // Consume the temp token — prevent replay
        Cache::forget($cacheKey);
        Cache::forget("login_2fa_attempts:{$tempToken}");

        // Issue real tokens
        $tokenName = $device['device_name'] ?? ($device['device_type'] ?? 'login');
        $token = $user->createToken($tokenName, ['*']);

        $token->accessToken->update([
            'device_type' => $device['device_type'] ?? null,
            'device_name' => $device['device_name'] ?? null,
            'ip_address' => request()->ip(),
        ]);

        $refreshToken = $this->issueRefreshToken($user, $token->accessToken->getKey());

        AuditLog::log('user.login_2fa_completed', $user, $user, null, null, [
            'ip' => request()->ip(),
        ]);

        return [
            'user' => $user->fresh(),
            'token' => $token,
            'refresh_token' => $refreshToken,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Logout
    |--------------------------------------------------------------------------
    */

    /**
     * Log out by revoking the current access token and its refresh token family.
     */
    public function logout(User $user, ?string $refreshToken = null): void
    {
        // Web clients in cookie mode also send their refresh token; revoke
        // its whole family so the cookie can't mint new access tokens.
        if ($refreshToken) {
            $model = RefreshToken::where('token', hash('sha256', $refreshToken))
                ->where('user_id', $user->id)
                ->first();
            $model?->revokeFamily();
        }

        /** @var PersonalAccessToken|null $currentToken */
        $currentToken = $user->currentAccessToken();

        if ($currentToken) {
            // Revoke the access token
            $currentToken->delete();

            // Revoke all refresh tokens in the family
            RefreshToken::where('access_token_id', $currentToken->getKey())
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }

        AuditLog::log('user.logout', $user, $user, null, null, [
            'ip' => request()->ip(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Token Refresh
    |--------------------------------------------------------------------------
    */

    /**
     * Refresh an access token using a refresh token.
     *
     * Implements rotation:
     *  1. Validate the provided refresh token
     *  2. Revoke the old refresh token
     *  3. Issue a new access + refresh token pair within the same family
     *
     * If a revoked refresh token is reused, the ENTIRE family is revoked
     * (token theft detection).
     *
     * @param  string  $refreshTokenPlain  The raw refresh token from the client
     * @return array{user: User, token: NewAccessToken, refresh_token: RefreshToken}
     *
     * @throws AuthenticationException
     */
    public function refreshToken(string $refreshTokenPlain): array
    {
        // Find the refresh token by its hashed value
        $refreshToken = RefreshToken::where('token', hash('sha256', $refreshTokenPlain))->first();

        if (! $refreshToken) {
            throw new AuthenticationException('Invalid refresh token.');
        }

        // Check expiry
        if ($refreshToken->expires_at->isPast()) {
            throw new AuthenticationException('Refresh token has expired. Please log in again.');
        }

        // Token theft detection: if the token was already revoked, someone
        // is replaying it — revoke the entire family
        if ($refreshToken->revoked_at !== null) {
            $refreshToken->revokeFamily();

            AuditLog::log('security.token_theft_detected', null, $refreshToken, null, null, [
                'token_family' => $refreshToken->token_family,
                'ip' => request()->ip(),
            ]);

            throw new AuthenticationException(
                'Security alert: This refresh token has been revoked. All sessions for this login have been terminated. Please log in again.'
            );
        }

        return DB::transaction(function () use ($refreshToken): array {
            // Revoke the old refresh token
            $refreshToken->revoke();

            // Revoke the old access token
            PersonalAccessToken::where('id', $refreshToken->access_token_id)->delete();

            // Get the user — a suspended/banned/deleted account must not
            // be able to mint new access tokens.
            $user = $refreshToken->user;

            if (! $user || ! $user->canLogin()) {
                // Throwing rolls this transaction back; the refresh is
                // denied either way, and the admin action that disabled the
                // account is what revokes its sessions.
                throw new AuthenticationException('This account can no longer sign in.');
            }

            // Issue a new access token
            $newAccessToken = $user->createToken('refresh', ['*']);

            // Issue a new refresh token in the same family
            $newRefreshToken = $this->issueRefreshToken(
                $user,
                $newAccessToken->accessToken->getKey(),
                $refreshToken->token_family // Keep the same family
            );

            return [
                'user' => $user->fresh(),
                'token' => $newAccessToken,
                'refresh_token' => $newRefreshToken, // ['model' => RefreshToken, 'plain_text' => string]
            ];
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Verification Codes (OTP)
    |--------------------------------------------------------------------------
    */

    /**
     * Generate a verification code and store its hash.
     *
     * Only an HMAC of the code is stored, so a database (or log) leak
     * doesn't expose live codes. The plain code is returned for the
     * email/SMS and is never persisted.
     *
     * @return string The 6-digit code (for email/SMS sending)
     */
    public function sendVerificationCode(User $user, VerificationCodeType $type): string
    {
        // Invalidate previous unused codes of this type
        VerificationCode::where('user_id', $user->id)
            ->where('type', $type)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        VerificationCode::create([
            'user_id' => $user->id,
            'type' => $type,
            'code' => $this->hashCode($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes($type->expiryMinutes()),
        ]);

        return $code;
    }

    /**
     * Generate an email verification code and queue the notification email.
     *
     * Combines OTP generation with email dispatch so every caller that needs
     * to send an email verification code gets both behaviours automatically.
     *
     * @return string The 6-digit code (useful for tests / dev introspection)
     */
    public function sendEmailVerification(User $user): string
    {
        $code = $this->sendVerificationCode($user, VerificationCodeType::EmailVerification);

        Mail::to($user)->queue(
            new VerificationCodeMail($user, $code)
        );

        return $code;
    }

    /**
     * Generate a phone verification code and queue the SMS.
     *
     * Mirrors sendEmailVerification() so callers get code generation and
     * SMS dispatch together.
     *
     * @return string The 6-digit code (useful for tests / dev introspection)
     */
    public function sendPhoneVerification(User $user): string
    {
        $code = $this->sendVerificationCode($user, VerificationCodeType::PhoneVerification);

        SendPhoneVerificationSms::dispatch($user->phone, $code);

        return $code;
    }

    /**
     * Verify a verification code.
     *
     * Checks the latest live code under a row lock. Each wrong guess is
     * counted; after VerificationCode::MAX_ATTEMPTS the code is burned and
     * the user must request a new one. This caps guessing per account no
     * matter how many IPs an attacker uses.
     *
     * @return bool Whether the code is valid
     */
    public function verifyCode(User $user, VerificationCodeType $type, string $code): bool
    {
        return DB::transaction(function () use ($user, $type, $code): bool {
            /** @var VerificationCode|null $record */
            $record = VerificationCode::where('user_id', $user->id)
                ->where('type', $type)
                ->valid()
                ->latest('created_at')
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return false;
            }

            if (hash_equals($record->code, $this->hashCode($code))) {
                $record->markUsed();

                return true;
            }

            $attempts = $record->attempts + 1;
            $record->update([
                'attempts' => $attempts,
                // Burn the code once the guess budget is spent
                'used_at' => $attempts >= VerificationCode::MAX_ATTEMPTS ? now() : null,
            ]);

            if ($attempts >= VerificationCode::MAX_ATTEMPTS) {
                AuditLog::log('security.otp_attempts_exhausted', $user, $user, null, null, [
                    'type' => $type->value,
                    'ip' => request()->ip(),
                ]);
            }

            return false;
        });
    }

    /** Keyed hash of an OTP: useless without the app key. */
    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /*
    |--------------------------------------------------------------------------
    | Password Reset
    |--------------------------------------------------------------------------
    */

    /**
     * Send a password reset code.
     */
    public function sendPasswordResetCode(string $email): void
    {
        $user = User::where('email', $email)->first();

        if ($user) {
            $code = $this->sendVerificationCode($user, VerificationCodeType::PasswordReset);

            Mail::to($user)->queue(
                new PasswordResetCodeMail($user, $code)
            );
        }

        // Always return success — don't reveal whether the email exists
    }

    /**
     * Reset the user's password using a verification code.
     */
    public function resetPassword(string $email, string $code, string $newPassword): void
    {
        $user = User::where('email', $email)->first();

        // Same error for an unknown email as for a wrong code — don't reveal
        // which emails have accounts.
        if (! $user || ! $this->verifyCode($user, VerificationCodeType::PasswordReset, $code)) {
            throw ValidationException::withMessages([
                'code' => ['The verification code is invalid or has expired.'],
            ]);
        }

        $oldPassword = $user->password;
        $user->update(['password' => $newPassword]);

        // Revoke all existing tokens — force re-login on all devices
        $user->tokens()->delete();
        RefreshToken::where('user_id', $user->id)->update(['revoked_at' => now()]);

        event(new PasswordReset($user));

        AuditLog::log('user.password_reset', $user, $user, null, null, [
            'ip' => request()->ip(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Email & Phone Verification
    |--------------------------------------------------------------------------
    */

    /**
     * Verify the user's email address.
     */
    public function verifyEmail(User $user, string $code): bool
    {
        if (! $this->verifyCode($user, VerificationCodeType::EmailVerification, $code)) {
            return false;
        }

        $user->update(['email_verified_at' => now()]);

        AuditLog::log('user.email_verified', $user, $user, null, [
            'email_verified_at' => $user->email_verified_at,
        ]);

        return true;
    }

    /**
     * Verify the user's phone number.
     */
    public function verifyPhone(User $user, string $code): bool
    {
        if (! $this->verifyCode($user, VerificationCodeType::PhoneVerification, $code)) {
            return false;
        }

        $user->update(['phone_verified_at' => now()]);

        AuditLog::log('user.phone_verified', $user, $user, null, [
            'phone_verified_at' => $user->phone_verified_at,
        ]);

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Device Token Management
    |--------------------------------------------------------------------------
    */

    /**
     * Register or update a device token for FCM push notifications.
     */
    public function registerDeviceToken(User $user, string $token, ?string $deviceType = null, ?string $deviceName = null): DeviceToken
    {
        // A device token identifies a phone, not a person. If someone else
        // was signed in on this phone before, stop sending THEIR
        // notifications here.
        DeviceToken::where('token', $token)->where('user_id', '!=', $user->id)->delete();

        return DeviceToken::updateOrCreate(
            ['user_id' => $user->id, 'token' => $token],
            [
                'device_type' => $deviceType,
                'device_name' => $deviceName,
                'last_used_at' => now(),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Session Management
    |--------------------------------------------------------------------------
    */

    /**
     * List all active sessions (Sanctum tokens) for the authenticated user.
     */
    public function listSessions(User $user): array
    {
        return $user->tokens()
            ->orderBy('last_used_at', 'desc')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'device_type' => $token->device_type,
                'device_name' => $token->device_name,
                'ip_address' => $token->ip_address,
                'last_used_at' => $token->last_used_at?->toISOString(),
                'created_at' => $token->created_at->toISOString(),
                'is_current' => $token->id === ($user->currentAccessToken()?->id),
            ])
            ->toArray();
    }

    /**
     * Revoke a specific session (token) by ID.
     */
    public function revokeSession(User $user, string $tokenId): void
    {
        $token = $user->tokens()->where('id', $tokenId)->first();

        if ($token) {
            // Don't allow revoking the current token via this method —
            // use logout() for that
            if ($token->id === $user->currentAccessToken()?->id) {
                throw new \InvalidArgumentException('Use the logout endpoint to revoke your current session.');
            }

            $token->delete();

            // Revoke associated refresh tokens
            RefreshToken::where('access_token_id', $tokenId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }

        AuditLog::log('user.session_revoked', $user, $user, null, null, [
            'token_id' => $tokenId,
            'ip' => request()->ip(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Two-Factor Authentication
    |--------------------------------------------------------------------------
    */

    /**
     * Enable two-factor authentication for the user.
     *
     * @return array{secret: string, qr_code_url: string}
     */
    public function enableTwoFactor(User $user): array
    {
        $google2fa = new Google2FA;

        $secret = $google2fa->generateSecretKey();

        $user->update([
            'two_factor_secret' => encrypt($secret),
            'two_factor_enabled' => false, // Requires verification before full enable
        ]);

        $qrCodeUrl = $google2fa->getQRCodeUrl(
            'Olujise',
            $user->email,
            $secret
        );

        AuditLog::log('user.2fa_initiated', $user, $user);

        return [
            'secret' => $secret,
            'qr_code_url' => $qrCodeUrl,
        ];
    }

    /**
     * Disable two-factor authentication.
     */
    /**
     * Check a code from the user's authenticator app for a sensitive action
     * by an already signed-in user (e.g. turning 2FA off).
     *
     * Same replay protection as login (a code's time slot is single-use) and
     * at most 5 wrong codes per 15 minutes, so a stolen session can't
     * brute-force its way past 2FA.
     *
     * @throws ValidationException
     */
    public function assertTwoFactorCode(User $user, string $code): void
    {
        $attemptsKey = "2fa_confirm_attempts:{$user->id}";
        if ((int) Cache::get($attemptsKey, 0) >= 5) {
            throw ValidationException::withMessages([
                'code' => ['Too many invalid codes. Try again in 15 minutes.'],
            ]);
        }

        $secret = $user->two_factor_secret ? decrypt($user->two_factor_secret) : null;
        $lastSlotKey = "2fa_last_slot:{$user->id}";
        $slot = $secret
            ? (new Google2FA)->verifyKeyNewer($secret, $code, (int) Cache::get($lastSlotKey, 0))
            : false;

        if ($slot === false) {
            $attempts = (int) Cache::increment($attemptsKey);
            if ($attempts === 1) {
                Cache::put($attemptsKey, 1, now()->addMinutes(15));
            }
            if ($attempts >= 5) {
                AuditLog::log('security.2fa_confirm_attempts_exhausted', $user, $user, null, null, ['ip' => request()->ip()]);
            }

            throw ValidationException::withMessages([
                'code' => ['Invalid verification code.'],
            ]);
        }

        Cache::put($lastSlotKey, $slot, now()->addMinutes(5));
        Cache::forget($attemptsKey);
    }

    public function disableTwoFactor(User $user): void
    {
        $user->update([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
        ]);

        AuditLog::log('user.2fa_disabled', $user, $user);
    }

    /*
    |--------------------------------------------------------------------------
    | Private Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Issue a new refresh token for the given user and access token.
     *
     * The token stored in the DB is a SHA-256 hash — the plaintext is
     * returned in the result array and MUST be sent to the client.
     * The plaintext is never stored on the server.
     *
     * @param  string|null  $family  Token family (null = new family)
     * @return array{model: RefreshToken, plain_text: string}
     */
    private function issueRefreshToken(User $user, string $accessTokenId, ?string $family = null): array
    {
        $plainText = Str::random(80);
        $family = $family ?? Str::random(40);

        $model = RefreshToken::create([
            'access_token_id' => $accessTokenId,
            'user_id' => $user->id,
            'token' => hash('sha256', $plainText),
            'token_family' => $family,
            'expires_at' => now()->addDays(30),
        ]);

        return [
            'model' => $model,
            'plain_text' => $plainText,
        ];
    }
}
