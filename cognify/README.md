# Cognify authentication integration

The page uses Google Identity to obtain a credential, then exchanges it with the external Cognify backend. JWTs must never be returned to this page for URL/localStorage persistence.

The external backend and Chrome extension are not in this repository. They must be upgraded with the page; the old JWT response contract is no longer accepted.

Extension sign-in starts at `/cognify/auth?source=extension&state=...&code_challenge=...`. The extension creates a random state (32–128 URL-safe characters), retains its PKCE verifier, and supplies an S256 challenge (43 URL-safe characters).

`POST /cognify/api/v1/auth/exchange` receives `googleToken`, `mode: extension_code`, `state`, `codeChallenge`, and `codeChallengeMethod: S256`. It must return `{success:true, authorizationCode, state}`. The random, one-use authorization code must expire quickly and be bound to the challenge and extension client. The page returns `?code=...&state=...&success=true` through its same-origin URL. The extension validates state and redeems the code with its retained verifier. The backend must verify Google credentials and enforce the client/PKCE binding.

Web mode sends `mode: web_session`; the backend establishes a secure HttpOnly SameSite session cookie and returns `{success:true, sessionEstablished:true}`. No browser JWT storage is used.

The exposed legacy JWT secret has been removed from this source. **Rotate it on the actual backend** and invalidate affected sessions as appropriate. The prior value remains in Git history; removing a line does not resolve the exposure.

See [deployment dependencies](../docs/RELIABILITY_AUTH_ROLLOUT.md) for details. Never restore the old secret or token-URL flow as a fallback.
