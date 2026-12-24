### Authentication Container

Container path: `app/Containers/AppSection/Authentication`

### Scope

- User/admin authentication flows (web + API).
- OAuth2 token issue/refresh/revoke via Laravel Passport.
- Email verification and password reset.
- Web login/logout endpoints.

### API Routes

API route files:
- `app/Containers/AppSection/Authentication/UI/API/Routes/RevokeToken.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/Passport.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/WebClient/IssueToken.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/WebClient/RefreshToken.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/PasswordReset/ForgotPassword.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/PasswordReset/ResetPassword.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/EmailVerification/Send.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/EmailVerification/Verify.v1.private.php`
- `app/Containers/AppSection/Authentication/UI/API/Routes/Welcome.v1.private.php`

Web route files:
- `app/Containers/AppSection/Authentication/UI/WEB/Routes/Login.php`
- `app/Containers/AppSection/Authentication/UI/WEB/Routes/Logout.php`
- `app/Containers/AppSection/Authentication/UI/WEB/Routes/Home.php`

Auth notes:
- Guard is Passport-based and defaults to `api`.
- Token issuance uses configured OAuth clients (`web`, `member`, `mobile`).

### Main Config

- `app/Containers/AppSection/Authentication/Configs/appSection-authentication.php`
- `app/Containers/AppSection/Authentication/Configs/passport.php`

Common env keys:
- `CLIENT_WEB_ID`, `CLIENT_WEB_SECRET`
- `CLIENT_MEMBER_ID`, `CLIENT_MEMBER_SECRET`
- `CLIENT_MOBILE_ID`, `CLIENT_MOBILE_SECRET`
- `API_TOKEN_EXPIRES`, `API_REFRESH_TOKEN_EXPIRES`
- `AUTH_WEB_LOGIN_THROTTLE`
- `AUTH_WEB_REFRESH_THROTTLE`
- `AUTH_WELCOME_THROTTLE`
- `AUTH_FORGOT_PASSWORD_THROTTLE`, `AUTH_RESET_PASSWORD_THROTTLE`
- `AUTH_SEND_VERIFICATION_THROTTLE`
- `AUTH_VERIFY_EMAIL_THROTTLE`
- `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`, `PASSPORT_CONNECTION`

### Operational Notes

- OAuth token TTL and refresh TTL are controlled centrally in auth config.
- Passport keys must exist before issuing tokens.
- Use separate OAuth client IDs/secrets per channel to keep revocation/rotation isolated.
- Public auth routes (`clients/web/login`, `clients/web/refresh`) are rate-limited via `appSection-authentication.throttle`.
- There is no self-registration: an admin creates accounts with `POST /v1/users`.
- Only accounts with status `active` can log in, refresh a token or use an existing token or web session (`AuthServiceProvider`, `ActiveUserRefreshTokenRepository`).
- Leaving `active` or resetting the password revokes every token; changing your own password keeps only the current one (`User::booted`).
- Password reset routes (`forgot-password`, `reset-password`) are also rate-limited via the same throttle config group.
- Sensitive authenticated routes (`email/verify`, `email/verification-notification`) are also rate-limited via the same throttle config group.
- Sensitive flows also emit audit trail entries in `audit_histories` (web client login, logout/revoke token, password reset success, email verification success).

### Tests

Available tests:
- `app/Containers/AppSection/Authentication/Tests`

Run:

```bash
php artisan test app/Containers/AppSection/Authentication/Tests
```

### Change Log

- `2026-04-09`: Factory split — each factory (FLS/PD) uses its own `.env.fls`/`.env.pd` with dedicated `CLIENT_WEB_ID`/`CLIENT_WEB_SECRET`. No more shared or prefixed keys.
- `2026-02-07`: Added dedicated Authentication container documentation.
