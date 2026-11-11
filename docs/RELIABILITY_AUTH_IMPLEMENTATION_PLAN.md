# Reliability, Clerk login, and CRM signup implementation plan

Prepared: 2026-10-24. This document records the original review and plan. Implementation is now in the working tree; see [rollout and verification](RELIABILITY_AUTH_ROLLOUT.md) for delivered behavior, configuration, and remaining external launch dependencies.

## 1. Recommendation

Keep the existing static HTML/vanilla JavaScript + PHP/MySQL architecture. Fix submission correctness and authentication security first, introduce shared recovery components, then add public Clerk login and progressive CRM onboarding. A framework migration is unnecessary for this work.

Public content should remain available to visitors. After five seconds, offer a dismissible sign-in/sign-up invitation. Login establishes identity; a separate, short profile form captures service interests. Account creation alone must not enroll someone in a program, mark a donation paid, grant staff permissions, or subscribe them to marketing.

## 2. Review coverage and verification

Reviewed the frontend scripts and page patterns, application/support/research handlers and schemas, chatbot API/admin/authentication, Apache routing/caching, deployment/CI, and CMS integration documentation/scripts. The tracked tree contains 252 HTML files: 248 site/template pages and four CI harness pages; 235 are certificate pages.

Checks performed locally:

| Check | Result | Interpretation |
| --- | --- | --- |
| `npm run lint:html` | Pass | Covers only the ten pages in `ci/primary-html.txt`. |
| `python3 ci/htaccess-route-check.py` | Pass; 478 request paths | Emulates routing; does not prove deployed Apache behavior. |
| `python3 ci/check-assets.py` | Pass; 246 pages, 49 missing references accepted | Research Scholars pages are omitted by its directory list. |
| `python3 ci/chatbot-knowledge-check.py` | Pass; seven reviewed knowledge files | Existing knowledge/deploy boundaries align. |
| JavaScript syntax sweep | 59 standalone/inline script units; zero syntax failures | Syntax success does not guarantee DOM or network correctness. |
| Expanded HTML validation of certificates, Research Scholars, and legacy supporter page | 235 files with findings; 765 total findings | 734 close-order, 18 element-occurrence, 13 raw-character findings. These pages are outside normal primary-page linting. |
| Isolated Node reproduction of `scrollActive()` | Throws a null `classList` TypeError | Uses a section without a matching navigation link, as exists on the homepage. |
| Isolated reproduction of supporter response handling | HTML HTTP 200 becomes `{success: true}` | Confirms a false-success path without saving data. |

PHP is not installed in this environment, so PHP syntax/auth/content suites and database integration were not executed. No browser surface was available for visual or interactive testing. Server-only configuration, Cognify's exchange endpoint, CRM internals, and live hosting state are outside this repository. Their availability, schema, and security must be verified in staging. No production forms were submitted.

## 3. Prioritized findings

Severity reflects impact; items requiring deployment confirmation are explicitly identified.

| Priority | Evidence | Problem and planned resolution |
| --- | --- | --- |
| P0 | `cognify/.htaccess:12` | A JWT signing secret is committed. Rotate it on the real authentication backend, invalidate affected sessions as appropriate, move it to server-managed configuration, remove the tracked value, and add a secret scanner. Removing it from the latest commit does not undo exposure. Never copy its value into logs or this plan. |
| P1 | `cognify/auth.js:127,154,216` | The extension redirect carries a base64-encoded JWT and user data in a query string; web mode stores the JWT in localStorage. Coordinate a one-time, short-lived authorization-code exchange with state/PKCE and the extension/backend owners. Base64 is not protection. Remove token URL/log exposure; use an appropriate secure web session. This requires code outside this repository. |
| P1 | `support.html:837`, `ethioware_supporter_registration.html:550` | Malformed/non-JSON HTTP 200 responses can produce a success screen. Require a successful HTTP status AND a valid JSON response with `success === true`; otherwise preserve the form and show a retryable error. |
| P1 | `apply.html:574–612` | Application form is hidden and progress reaches 100% before the save succeeds. Failure leaves no clear edit/retry path; storage access also occurs outside the request's try block. Introduce explicit editing/submitting/saved/failed/unknown states and restore retry/edit controls. |
| P1 | `assets/js/main.js:232–243` | Scroll handling dereferences a missing matching nav link. Guard the lookup and optional DOM nodes; add regression coverage for homepage sections without nav entries. |
| P1 | `apply-submit.php:158–204` | CMS mirroring is synchronous despite the fire-and-forget comment; it can delay the response by five seconds and failures have no durable retry. Replace it with a transactional outbox and scheduled retry worker. |
| P1 | Form PHP handlers; `chatbot/api/lib.php` | Input helpers accept typed strings, but request fields can be arrays; several write/execute paths and DB bootstrap errors lack consistent exception handling. Validate types and sizes before use, catch database failures, and standardize safe JSON errors. Research signup directly requires a possibly missing config file. |
| P1 | `.htaccess`, `.deployignore` | No explicit root deny rules for internal documents/schema/scripts or custom error documents. Deploy excludes do not cover every internal artifact, including root `SKILL.md`, some scripts, and Research Scholars SQL. Deny sensitive/internal paths and file types, disable indexes, tighten deploy exclusions, and verify HTTP denial on staging. Actual public exposure is not confirmed locally. |
| P2 | Forms; `research-scholars/signup.html:485` | No bounded submission timeout across the main forms; retries are not idempotent. A lost response after a committed INSERT can create duplicates. Add request IDs, server-side idempotency, and an honest “confirmation unavailable” state. Check HTTP status consistently in Research Scholars too. |
| P2 | `assets/js/main.js:264`, inline theme code, application/chatbot storage calls | Storage-denied/quota conditions can stop initialization or submission. Add guarded storage with memory fallback; isolate optional animation, theme, analytics, and auth initialization. |
| P2 | `ci/known-missing-assets.txt`; certificate HTML | 49 known asset references are broken, and certificate markup is widely invalid. Restore original assets where available; otherwise show an accurate “image unavailable” placeholder without inventing certificate content. Normalize markup through a repeatable transformation and inspect representative pages. Preserve every existing short URL and learner-specific record. |
| P2 | `assets/js/main.js:60–72`; `.htaccess` | Client navigation creates paths such as `/about`, but Apache has no corresponding homepage-section route. Refreshing/bookmarking these paths can 404. Prefer `/#about` canonical hash navigation and add compatibility redirects for old section paths. Validate against real Apache. |
| P2 | `apply.html:9`; certificate templates; third-party embeds | Application/certificate layout depends on runtime Tailwind CDN; external fonts/icons/media have limited fallback. Generate a local stylesheet, supply system fonts/local essential icons, and give embeds direct links plus contextual fallback copy. |
| P2 | `chatbot/admin/export.php:15`; `leads_query.php:77–126` | CSV quoting alone does not prevent spreadsheet formula execution from lead fields. Escape formula-leading cells. Replace lexicographic `MAX(detail)` with the latest step by event ordering; check grouping under `ONLY_FULL_GROUP_BY`, and stream/bound exports instead of loading everything into memory. SQL-mode behavior needs DB verification. |
| P2 | `chatbot/admin/auth.php`; `chatbot/admin/clerk.php` | Staff Clerk login becomes a separate PHP session with an eight-hour idle timeout; revoking Clerk access does not automatically invalidate that session. Add an absolute expiry and a defined revocation/revalidation policy. Require a verified email for email/domain-based admission and retain explicit staff authorization. |
| P2 | `chatbot/api/chat.php`; `assets/js/chatbot.js:371–389` | Some gate/contact paths invoke external work outside the normal message rate-limit path. Apply limits and body caps to every request type. The widget clears its abort timer before consuming the response body; keep it active through parsing. Widget is currently commented out on public pages; keep enablement separate from this launch. |
| P2 | `.htaccess` cache policy; CI | Long-lived caches use mutable asset filenames. Version changed assets and the service-worker cache. Expand CI beyond the four selected JS files and primary HTML subset; `npm test` currently always fails as a placeholder. |
| P3 | `apply-submit.php:20`; README/technical docs | Cohort remains hardcoded to `Aug`; documents describe some inactive/older features. Make cohort explicit server configuration and verify current program content with the team. Update docs from final behavior. |

Additional hardening belongs alongside these fixes: request body limits, per-endpoint abuse protection, same-origin/CSRF protection for cookie-authenticated writes, `Cache-Control: no-store` for personal data, and redacted structured logs. Introduce a tested CSP in report-only mode before enforcement because existing inline scripts and application embeds need explicit treatment.

## 4. Graceful degradation and recovery design

Create shared, accessible components rather than replacing the entire site for every failed dependency. Keep public content readable and use a full-page state only when navigation cannot load. Copy must not promise a draft or submission was saved unless that operation actually succeeded.

| Failure | Visitor experience | Recovery behavior |
| --- | --- | --- |
| Connection lost on an open page | Nonblocking banner: “You're offline. You can keep reading. Reconnect to submit.” | Preserve input; offer Retry. Use `online`/`offline` as hints and actual request results as evidence. Do not repeatedly reload. |
| Offline navigation after a prior visit | Lightweight local offline page with Home, cached program information, and Retry | Service worker supplies a precached fallback and only explicitly allowlisted public content. |
| First-ever visit while fully offline | Browser-owned connection error | A site cannot serve its own screen before any page/service worker has been downloaded. Document this limit. |
| Slow or timed-out submission | “This is taking longer than expected. We couldn't confirm whether it was received.” | Preserve input and idempotency key; retry safely or check status. Do not claim failure if the server may have committed. |
| Validation error, 400/422 | Field-specific inline message and error summary | Focus first invalid field; preserve other values. |
| Duplicate research signup, 409 | “This email is already registered.” | Offer sign-in or contact support without creating another lead. |
| Expired session, 401 | “Your session expired. Sign in to continue.” | Reauthenticate, then resume the same profile draft and safe return path. |
| Forbidden action, 403 | “This account doesn't have access to this area.” | Offer account switch or public navigation; no access downgrade. |
| Rate limit, 429 | “Too many attempts. Try again shortly.” | Respect `Retry-After`; disable repeated actions during cooldown. |
| PHP/MySQL outage, 500/503; HTML response where JSON expected | Local form error: “We couldn't confirm your submission. Your entries are still here.” | Retry/edit and support contact; expose a request ID, not PHP errors or configuration details. |
| Clerk script blocked, initialization failure, or provider outage | “Sign-in is temporarily unavailable.” | Keep browsing and explicit retry available. Protected writes remain protected; existing guest forms can retain guest submission. |
| CRM unavailable after local save | Normal saved-profile confirmation | Queue sync, retry on the server, alert staff if failures persist. CRM failure must not cause a duplicate signup or a false “unsaved” screen. |
| Image, video, document, review widget, font, or icon failure | Local placeholder, text label, direct media link, or system font | Failure stays inside that component. Cross-origin iframe load events do not prove usable content; always supply the direct link. |
| JavaScript or storage unavailable | Readable navigation/content, contact details, and usable form fallback | Add `noscript` guidance and native form behavior or a server-rendered fallback. Use an in-memory draft if browser storage is blocked. |
| Unknown URL / planned maintenance | Branded 404 / 503 page | Return the real HTTP status; 503 includes `Retry-After`. Avoid soft-404 HTTP 200 pages. |

Implementation pieces:

- `assets/js/reliability.js`: bounded fetch/JSON handling, error classification, guarded storage, component initialization boundaries, and connectivity banner. Keep the timeout through body consumption. Never automatically replay a write unless idempotency is supported.
- `assets/css/states.css`: shared banners, inline errors, empty states, retry panels, reduced-motion behavior, and accessible dialog/focus states.
- `offline.html`, `404.html`, `503.html`, and `sw.js`: self-contained local fallback assets and explicit cache policy. Never cache Clerk traffic, admin pages, APIs, form POSTs, tokens, or personalized responses. Cache cleanup and a kill switch are required.
- Shared PHP helpers: consistent `{success, code, message, field_errors?, request_id}` errors, status codes, sanitized exception logging, and no-store headers.
- Drafts: keep them in memory by default. If offering “save on this device,” explain it, store only necessary values with expiry, clear on completion/logout, and never store tokens. Shared-device privacy matters for learners.

Acceptance: no global blocking error screen for an optional widget; every form can recover without retyping during the same open-page session; retries do not duplicate saved data; status messages are announced to assistive technology.

## 5. Clerk login and the five-second trigger

Use Clerk's JavaScript integration with the existing static frontend; no React rewrite is needed. Use the currently supported SDK and test it alongside the older staff integration before upgrading shared code. Official reference: [JavaScript quickstart](https://clerk.com/docs/js-frontend/getting-started/quickstart).

Suggested interaction contract:

1. Render an explicit Sign in button immediately. Start counting five seconds of visible page time once the public page initializes; do not wait for analytics or optional media.
2. Resolve Clerk state before prompting. At five seconds, show a dismissible invitation for signed-out visitors; an already authenticated visitor gets the account button instead. If Clerk is slow, defer the invitation until state is known and enforce a bounded initialization timeout.
3. Use an in-page dialog or compact invitation, not an automatically opened browser popup or forced redirect. The visitor chooses Continue with Google or Continue with email through Clerk's supported components.
4. Show at most once per browsing session; carry the timer/dismissal across same-origin page navigation using guarded session storage. Provide “Maybe later,” Escape, focus containment/restoration, and keyboard access. With storage blocked, fall back to per-document suppression.
5. Install the prompt only in the top-level document. Suppress it on admin, Cognify, login/callback, and privacy pages. On public certificate pages, keep the invitation compact and nonblocking. During active application/support/payment interaction or another open dialog, defer it until that interaction ends; do not interrupt form input at the five-second mark.
6. After authentication, returning users resume their page. New or incomplete profiles see the short service-interest form. Saving can be resumed later; incomplete onboarding does not hide public content.
7. Sign-out clears local personal drafts and resets the account UI. Restore safe same-origin return paths only; reject external redirect parameters.

Keep public users and staff authorization distinct. The existing staff setup recommends restricting Clerk signup to staff; do not simply turn that restriction off on a production instance. Recommended default: a dedicated public Clerk application and the existing restricted staff application. If a shared application is chosen, audit every staff gate before public signup is enabled. Client-editable profile roles never grant admin access.

Public PHP profile endpoints verify Clerk session signatures, expected issuer, expiration/not-before, and explicit allowed origins, then derive the user ID from verified claims. Do not accept a caller-supplied user ID or email as proof of identity. Reuse reviewed verification primitives only after separating them from chatbot DB/config bootstrap and testing the public issuer. Clerk documents these checks in [manual JWT verification](https://clerk.com/docs/guides/sessions/manual-jwt-verification).

## 6. Mini signup: relevant information only

Identity is collected once through Clerk. Target approximately 30 seconds for the subsequent profile form.

| Field | Required? | CRM purpose |
| --- | --- | --- |
| Verified email | From Clerk | Reliable identity/contact; no second email field. |
| Preferred/full name | Required if not supplied by Clerk | Address the person appropriately. |
| “I'm here as…” | Required: learner, parent/guardian, mentor/volunteer, sponsor, organization/partner | Route to the right team and next step. This is a declared interest, not an authorization role. |
| “I'm interested in…” | Required, including “Not sure yet” | Career/pre-training sessions, Research Scholars, mentorship, sponsorship, or partnership. Show appropriate choices for the selected audience. |
| Grade/education stage | Learners only; include “Other” | Distinguish grades 10–12, graduate, university, and other stages for service matching. |
| Organization | Optional, shown to partners and mentors | Context for partnership/mentor follow-up. |
| Telegram/contact preference | Optional, only if they request follow-up there | Use Ethioware's existing contact channel without requiring a phone number from everyone. |
| Follow-up permission | Separate, unchecked choice | Record permission to contact about the selected service; keep marketing permission distinct if offered. |

Do not request GPA, school, nationality, research essay, detailed availability, donation amount, home address, date of birth, or mandatory phone number at account creation. Existing program/support applications can collect their relevant details later. Do not copy an email from Clerk as a verified alternate contact channel.

Record first/last seen, sanitized landing path, allowlisted campaign parameters, consent timestamp/version, and profile completion state on the server. Never send tokens or complete query strings to the CRM/analytics. Existing forms serve school-age learners: review the actual privacy and age/guardian requirements for the chosen audience before launch, rather than silently inventing an age threshold.

## 7. Storage, CRM integration, and consistency

Use MySQL as the durable store for service profiles and consent; Clerk owns authentication. Keep detailed profile information out of session tokens and client-writable metadata. Clerk distinguishes public/private/unsafe metadata in its [metadata documentation](https://clerk.com/docs/guides/users/extending).

Proposed migrations:

- `user_profiles`: internal ID, unique `(identity_provider, clerk_issuer, clerk_user_id)`, verified email snapshot, name, audience, completion state, optional role-specific fields, timestamps, and soft-delete state.
- `user_service_interests`: profile ID + service code with a unique pair, supporting multiple interests without duplicating contacts.
- `contact_consents`: profile ID, purpose/channel, granted/withdrawn, policy version, and timestamp.
- `crm_outbox`: unique event ID, profile ID, profile version, event type, attempts, next attempt, lock/lease, last redacted error, and delivered timestamp.
- `webhook_events`: unique provider event ID plus processing/version metadata for duplicate and ordering protection.
- Submission idempotency storage: endpoint, key, payload hash, result/status reference, and expiry; enforce uniqueness server-side.

Create `GET /api/profile.php` and authenticated `POST /api/profile.php`. The first authenticated save can lazily create a profile so it does not depend on webhook delivery. Save profile + consent + outbox event in one transaction. A cPanel cron worker sends CRM upserts with stable external IDs, bounded timeouts, exponential backoff, concurrency control, and a dead-letter/replay process.

The repository contains an Instatic application mirror, but does not prove that Instatic is the intended CRM. Keep a small CRM adapter boundary and confirm the target, authentication method, field mapping, and deletion behavior before wiring the destination. Start with Instatic if confirmed. Do not expose CRM credentials in browser code.

Signed Clerk webhooks handle user updates/deletion and identity reconciliation. Verify the raw-body signature and timestamp, persist event IDs, tolerate duplicates/out-of-order delivery, and avoid overwriting a newer profile with an older event. Webhooks are eventually consistent, so the synchronous profile save must work without waiting for them. See [Clerk webhook guidance](https://clerk.com/docs/guides/development/webhooks/syncing).

Link future applications/support submissions to the verified profile when available while retaining guest submission. Do not automatically attach historical applications or chatbot transcripts merely because someone types the same email. Any migration must verify identity, provenance, and appropriate access. Account deletion and consent withdrawal must propagate to CRM queues and downstream data according to the agreed retention policy.

## 8. Implementation sequence and completion gates

| Batch | Work | Completion gate |
| --- | --- | --- |
| 1 — Urgent correctness/security | Rotate exposed secret with backend owner; correct false success and application retry; fix navigation null dereference; block deployment of internal artifacts; add focused regressions | Forms cannot claim success without a confirmed save; critical auth exposure addressed; no new JS exceptions in primary journeys. |
| 2 — Shared resilience | Request/error helpers, idempotent writes, reliable backend JSON, connectivity banner, local CSS, component fallbacks, 404/503/offline pages | Offline/timeout/HTML-response/DB-failure scenarios preserve input and offer a useful next step; no duplicate writes. |
| 3 — Public Clerk | Configure development public app, shared auth module, five-second invitation, explicit login/account button, public server verification | Signed-in/out, dismissal, multiple pages, active form, embed, expired token, blocked Clerk, and staff-access isolation scenarios pass. |
| 4 — Profile and CRM | Mini signup, migrations, profile endpoints, consent, signed webhooks, outbox/cron, CRM adapter, account lifecycle | Repeated saves/webhooks create one logical profile; CRM outage does not lose signup; replay/update/delete paths work. |
| 5 — Content and coverage | Certificate markup/assets, route compatibility, cache versions, CI expansion, docs | All 235 short URLs preserved; all production HTML directories covered; missing assets restored or explicitly handled. |
| 6 — Staging and rollout | PHP/MySQL/Apache integration, keyboard/mobile/slow-network QA, monitoring, feature flags, rollback drill | Agreed acceptance matrix passes on staging; keys, domain configuration, cron, and CRM mapping verified before enabling production flags. |

Suggested PR boundaries follow these batches; do not ship a giant authentication/markup/CMS rewrite. Critical fixes can deploy first. Add separate server-controlled flags for the invitation, profile capture, CRM worker, and offline service worker. Apply additive migrations before code relies on them. Rollback should disable features without deleting saved profiles; account for rsync's lack of `--delete` when retiring files or a service worker.

## 9. Required acceptance tests

- CI: enumerate all tracked first-party JS and executable inline scripts; lint all production HTML including Research Scholars; check assets recursively; run PHP syntax and existing Clerk/content tests on a PHP runner; add an actual test script; scan secrets and deployed-file exclusions.
- Browser journeys: desktop/mobile sizes, keyboard-only navigation, reduced motion, denied storage, blocked fonts/CDNs, disabled JavaScript fallback, broken embeds, and public certificate routes.
- Network/server faults: offline before/after page load, reconnect, slow body after headers, 400/401/403/409/422/429/500/503, malformed JSON, HTML 200, lost response after DB commit, double clicks, and repeat retries.
- Auth: prompt at five visible seconds, session-wide dismissal, no iframe duplicate, no interruption during active forms, provider cancellation, Google/email flow, returning/incomplete profiles, sign-out, expired/invalid/wrong-issuer/wrong-origin tokens, signing-key rotation, and public users denied staff access.
- Data: wrong field types/oversize bodies, concurrent first signup, idempotency payload mismatch, duplicate/out-of-order/forged webhooks, failed CRM delivery/replay, consent withdrawal/deletion, and identity/profile creation before webhook arrival.
- Server: real Apache rewrites and status codes, internal file denial, no-store personal responses, HTTPS/proxy configuration, deployed schema/version, and scheduled-job permissions. Use disposable staging data, never real learner submissions.
- Observability: redacted request IDs and error categories, submission success/failure, prompt-to-login completion, profile completion, queue age/retries, and alerts for sustained outages. Exclude names, emails, tokens, and form text from analytics events.

Launch dependencies to resolve: public Clerk app/production domain setup; verified CRM destination and mapping; server/PHP/MySQL access and cron; external Cognify backend/extension coordination; program/cohort copy; and the final privacy/consent wording. None of these requires changing the current frontend architecture.
