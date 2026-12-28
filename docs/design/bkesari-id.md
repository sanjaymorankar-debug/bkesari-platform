# One bkesari ID: Google sign-in at the hub, project access by admin approval

This document is the contract for decision **D-039** (owner's decision, 17 Nov 2026). It supersedes the
per-project sign-in rule of D-008/D-036 for *who a person is*. D-035 (an email code is not a way into an
account set up by someone else) and D-036's built-in administrators (`smorankar`, `sonalimorankar`) stay.
**D-052** (owner's decision, 28 Dec 2026) adds registering with a user ID and password, and full access for
`HUB_OWNER_EMAILS`.
All times shown to people are IST (UTC + 5:30).

## 1. Who you are: the hub

| | |
|---|---|
| Account table | `users` in the hub database (`portal/sql/hub_schema.sql`): `id`, `email`, `name`, `picture`, `google_sub` (unique), `status` (`active` / `suspended` / `deleted`), `username` (the user ID, unique, optional), `role` (`member`, or `owner` for the built-in administrators; a **confirmed** address on `HUB_OWNER_EMAILS` counts as `owner`, worked out on each request and never stored), `email_verified`, `created_at`, `last_login_at`, plus the columns `portal/project-auth.js` needs. |
| Session | Cookie `bk_sid` on `Path=/`, `HttpOnly`, `Secure` (except plain-http localhost), `SameSite=Lax`. The database keeps only the SHA-256 of the token (`hub_sessions`). CSRF, rate limits, lockout and audit are `project-auth.js`'s. Sign-out, suspension and deletion take effect on the next request. |
| Sign-in page | `/auth/sign-in?next=<path>`: **Continue with Google** first, then user ID or email + password (the built-in administrators' username too), or the email code. |
| Registering | `/auth/register`: user ID, email, password. The row waits in `hub_registrations` (password as bcrypt, token as SHA-256, 48 hours, five password tries); the emailed link opens `/auth/confirm-email`, where the password is typed again and only then is the account made, confirmed. So nobody can hold, or prepare a known password for, someone else's address. An address that already has an account gets the same answer on screen and an email that says so. `/auth/forgot-password` → `/auth/reset-password`; the user ID and password can be chosen or changed on `/account`. |
| Google | `GET /auth/google/start?next=` → Google → `GET /auth/google/callback`. OpenID Connect, authorization code + PKCE (S256), `state` and `nonce`. The ID token's **signature is checked against Google's JWKS**, then `iss`, `aud`, `exp`, `nonce` and `email_verified = true`. The account is found by `google_sub`, else by email **only if that account's email is confirmed** (GoKesari's `allowDangerousEmailAccountLinking: false`), else created. |
| Env | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` (the same OAuth client as gokesari.com). Unset: Google is off, the button is hidden, the routes answer 404. |
| Redirect URIs | `https://bkesari.com/auth/google/callback`, `https://test.bkesari.com/auth/google/callback`, `https://dev.bkesari.com/auth/google/callback` (JavaScript origins: the three hosts). |
| Mobile | `/mobile-auth/start?app=<scheme>&challenge=<S256>` (system browser) → Google → `/mobile-auth/complete` → `<scheme>://auth-callback?code=…` → the app's WebView opens `/mobile-auth/finish?code=…&verifier=…` and gets its own `bk_sid`. The code is HMAC-signed, bound to the user and the PKCE challenge, and lasts two minutes (GoKesari's `src/server/mobile-auth.ts`). |

## 2. What you may open: project access

Projects come from `hub_projects` (`visibility`, `roles`):

| Project | Path | Visibility | Roles |
|---|---|---|---|
| Driving Simulator | `/driving-simulator/` | `open` | — |
| Environmental Activities | `/environment/` | `open` | — |
| ATIP | `/ATIP/` | `owner` (the built-in administrators and `HUB_OWNER_EMAILS` only, no request button) | owner |
| LadWani | `/ladwani/` | `approval`, **two steps** | member, karta, operator, admin |
| Education | `/edu/` | `approval` | parent, student, teacher, school_admin, admin |
| TaskList | `/tasklist/` (`/tasks/` redirects) | `approval` | viewer, editor, owner |

- A grant is a row in `project_access` (`user_id` = the hub user's id as text, `status` `active` / `revoked`).
  The built-in administrators (`role = owner`) hold the top role in every project without a row.
- A request is a row in `access_requests`; one pending request per person per project (unique index).
  A declined person may ask again 24 hours after the decision.
- LadWani's second step: after the hub grants access, the grant shows **Approved — awaiting LadWani
  verification** until LadWani's two operators have verified the person inside LadWani. LadWani reports its
  state on every response it sends to a signed-in hub user, in the response header
  `X-Bkesari-Project-State: verified | pending`; the hub stores it on the grant (`project_state`) and removes
  the header before the response leaves the hub.
- Every admin action (approve, decline, revoke, change role, suspend, grant) goes to `audit_log`; the person
  is emailed on approve, decline and revoke, the admins on each new request (`code@agtci.com`, D-034).

## 3. Enforcement (server side, at the hub, on every request)

For every request under `/ladwani/`, `/edu/` and `/tasklist/` (their APIs included):

1. Any `X-Bkesari-*` request header from the client is removed.
2. No `bk_sid` session → HTML: `302 /auth/sign-in?next=<original URL>`; API (`/api/` in the path or
   `Accept: application/json`): `401 {"error","signIn"}`.
3. Session, but no active grant (and not an owner) → HTML: `302 /access/request?project=<key>`; API: `403`.
4. Otherwise the request goes on with the identity headers below. The role comes from the database on this
   request; nothing from the client is believed.

Only `/ladwani/_next/static/` (immutable build files) skips the gate.

### Identity headers (hub → project)

| Header | Value |
|---|---|
| `X-Bkesari-User` | the hub user's id (digits) |
| `X-Bkesari-Email` | the confirmed email, lower-case |
| `X-Bkesari-Role` | the role of the active grant for this project |
| `X-Bkesari-Name` | the display name, base64url of UTF-8 (may be empty) |
| `X-Bkesari-Project` | `ladwani`, `edu` or `tasklist` |
| `X-Bkesari-Ts` | Unix time in seconds |
| `X-Bkesari-Sig` | base64url HMAC-SHA256, key `HUB_PROXY_SECRET`, over `bkesari-id-v1\n<project>\n<user>\n<email>\n<role>\n<name>\n<ts>` |

A project believes them only when `HUB_PROXY_SECRET` is set on its side, the signature matches
(timing-safe), `X-Bkesari-Project` is its own key, and `|now - ts| < 60` seconds. Otherwise it ignores
them completely (and its own sign-in, if it still has one, works as before). With a valid set, the project
finds its local user by `hub_user_id = X-Bkesari-User`, else by a **confirmed** email (then stores the hub id
on it), else creates one; it applies the role from the header; it signs that local user in for this request
(or its own session), and if its signed-in local user belongs to a different hub id, that session ends first.

### ATIP (D-054)

On the live server ATIP is an app of its own at `/atip` (Caddy), with its own accounts, so the gate above does not
cover it. `GET /hub/atip?next=/atip/…` sends a full-access administrator to `/atip/api/auth/hub?ticket=<payload>.<sig>`:
payload = base64url of JSON `{email, iat, exp, jti, next}` (two minutes), sig = base64url HMAC-SHA256, key
`ATIP_HUB_SECRET`, over `atip-hub-v1\n<payload>`. ATIP spends each `jti` once and opens the account that
`ATIP_HUB_LOGINS` names for the email, with its own status, MFA and role checks (ATIP-DEV `enterprise/hub_login.py`;
both test suites hold the same signed example). Unset: `/hub/atip` goes to `/ATIP/`. `next` is kept only for a request that
did not come from another site (`Sec-Fetch-Site: cross-site` gets `/atip/`): ATIP's cookie is `SameSite=Strict`, and
`/atip/zerodha/callback` stores a broker login when it is opened.

## 4. Migration

`node tools/link_accounts_to_hub.mjs` (dry run) / `--apply`: for each LadWani, Education and TaskList account
with a **confirmed** email, find or create the hub user with that email and create the `project_access` row for
the role the account already holds, so nobody loses access on day one. Accounts with no confirmed email,
reserved addresses and roles with no hub equivalent are listed in the report and left alone.

## 5. School sign-ins and invitations (D-053)

**The hub asks Education.** `POST <EDU_ORIGIN>/hub/school-sign-in` `{login, password}` and `/hub/invitation` `{token, email}`,
JSON, server to server. Each carries `X-Bkesari-Call-Ts` (Unix seconds, within 60 s) and `X-Bkesari-Call-Sig`: base64url
HMAC-SHA256, key `HUB_PROXY_SECRET`, over `bkesari-call-v1\n<path>\n<ts>\n<sha256 of the body, hex>`. Anything else is 404. Education
answers `{ok: true, name}` or `{ok: true, role, school}`, else `{ok: false, reason}`; it changes nothing. If it cannot be asked, sign-in says so (503).

**The account.** Its hub address is `<login>@students.bkesari.com`: a domain that receives no mail and that nobody can register, ask a
code for, reset or put on an account, at the hub or in Education. The gate lets it into `edu` only, as `student`. Education links it by
that address (never making an account) and keeps `LimitSchoolMadeAccounts` on it. Tries in 15 minutes: 10 per sign-in name, 60 per address
(a class shares one).

**What Education tells the hub**, in response headers the gate removes before the browser sees them:

| Header | Meaning |
|---|---|
| `X-Bkesari-School-End: <hub id>,…` | these passwords changed (by the school or the student): those people's hub sessions end, except the one that asked |
| `X-Bkesari-School-Own: <base64url email>` | this student confirmed an email of their own: their bkesari ID becomes that email, with the same access. If that email already has a bkesari ID, that one gets the access and the school's one closes |

Both touch only accounts on the students' domain.

**An invitation.** `/edu/invitations/<token>`, opened by someone signed in with no access to Education, leads to `/access/invitation/<token>`. It gives
nothing until they press Continue; then `project_access` gets the invited role with `approved_by` "invitation from <school>", and `audit_log` a `school-grant`.
