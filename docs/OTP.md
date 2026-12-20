# OTP login & sign-up

LiteBase supports one-time-code login through three channels. The API is the same as PocketBase's OTP endpoints; the phone/SMS/Bale parts are LiteBase extensions.

| Channel | Configure in **Settings → OTP** | Request body |
|---|---|---|
| E-mail | Gmail address + *App Password* (or any SMTP). Without SMTP it falls back to PHP `mail()` | `{"email": "user@example.com"}` |
| Bale (Safir) | `api-access-key` + numeric `bot_id` | `{"phone": "09171234567"}` |
| SMS (any HTTP API) | one or more providers (URL, method, headers, body); tried **in priority order**, the next one is used when a provider fails | `{"phone": "09171234567", "channel": "sms"}` |

If both Bale and SMS are enabled, a `phone` request uses Bale first; pass `"channel": "bale" | "sms" | "email"` to choose explicitly.

## Flow
1. `POST /api/collections/<auth>/request-otp` → `{"otpId": "…"}` (always, even for unknown targets — no user enumeration)
2. `POST /api/collections/<auth>/auth-with-otp` with `{"otpId": "…", "password": "<code>"}` → `{"token", "record", "meta": {"isNew": false}}`

```js
const { otpId } = await pb.collection('users').requestOTP('user@example.com');          // e-mail
const r = await pb.send('/api/collections/users/request-otp', { method: 'POST', body: { phone: '09171234567' } });  // Bale/SMS
const auth = await pb.collection('users').authWithOTP(otpId, userCode);
```

### Responses
| Status | Meaning |
|---|---|
| `200` | success (`otpId`, or token + record) — **a 200 on `request-otp` does not guarantee delivery** (by design); failures are in the log console |
| `400 Failed to authenticate.` | wrong / expired code, too many wrong attempts, unknown `otpId` — intentionally indistinguishable |
| `400` + `data.email/phone` | missing or invalid e-mail/phone (`validation_required`, `validation_is_email`, `validation_invalid_phone`) |
| `400 Failed to send the OTP message. The <channel> channel is not configured.` | channel disabled in settings |
| `400 The collection is not configured to allow OTP authentication.` | OTP switched off |
| `429` | rate limited |

Defaults: 6 digits, valid 180 s, 5 wrong attempts per code (all configurable). Codes are stored hashed and are single-use.

## Sign-up with only a phone number (no e-mail, no password)
Enable **Collection → Auth → "OTP sign-up"**. The collection needs a `phone`-type field (or none for e-mail sign-up).

- `request-otp` for a *new* number sends a real code; `auth-with-otp` then **creates the account** (`meta.isNew: true`). Existing numbers just log in.
- Profile completion: set a password with `PATCH /records/<id>` (`password`, `passwordConfirm`; no old password the first time, session is kept); add an e-mail with `request-email-change` → `confirm-email-change` (`{"token"}` only, while the account has no password).
- Phone numbers can only enter through OTP verification: ordinary users cannot send/change the phone field (`400 validation_locked`).
- Spend protection: Iranian mobile numbers only, 20 new-number requests/day per IP, global cap `otp.signupMaxPerHour` (default 100). When the cap is hit the API still answers `200` but sends nothing and logs a warning.
- Custom *required* fields stay empty at sign-up; don't mark profile fields required.
- Rule tip: set **Update** to "self only" (`id = @request.auth.id`).

## Phone field
`phone` normalises `9171234567`, `09171234567`, `+989171234567`, `989171234567`, `00989171234567`, Persian digits, spaces/dashes → **`+989171234567`**. `mobileOnly` restricts to `9xxxxxxxxx`. Filters on phone fields normalise the compared value too.

## SMS provider templates
Placeholders available in URL, headers and body: `{{phone}}` (98917…), `{{phone0}}` (0917…), `{{phone_plus}}`, `{{code}}`, `{{message}}`, `{{appName}}`. JSON bodies are escaped automatically; a provider is "successful" on HTTP 2xx (and, if set, when the response contains `successContains`).

```
URL:     https://sms.example.com/api/send
Method:  POST
Headers: Authorization: Bearer YOUR_TOKEN
         Content-Type: application/json
Body:    {"to": "{{phone0}}", "text": "{{message}}"}
```
The built-in "Kavenegar" and "SMS.ir" presets in the panel are **examples only** — verify them against your provider's documentation.

## Bale error codes (Safir)
`2` InternalServerError · `3` RateLimitExceeded · `4` InvalidInput · `8` InvalidPhone · `17` NotBaleUser · `20` PaymentRequired · `21` MaximumContactLimitReached

## Debugging
Admin panel → **Log console** → quick filter *OTP / e-mail / SMS*. Each attempt logs the provider, HTTP status, response snippet, SMTP replies and whether the next provider will be tried. Secrets and the code itself are masked.
