# Ethioware Journal implementation plan

> **Changed 2026-12-25:** enrollment verification and transcript collection were removed. Students sign in by email and submit directly. Parts of this plan that describe verification are historical.

**Target:** `https://ethioware.org/ethioware-journal` in the existing Ethioware website repository.
**Editorial owner:** Anteneh Yimmam, Education Lead.
**Status:** Design and implementation handoff, 22 November 2026. Routes, tables, roles, and jobs described as proposed below still need to be built. Production credentials and DOIs are issued during rollout.

## Purpose and agreed scope

Give high-school researchers a public, citable home for early research while they pursue publication in established journals. Any high-school student can be the submitting author, regardless of school, country, Ethioware membership, or Research Scholars enrollment. Readers can browse and download freely. External coauthors can confirm their contributions. Enrollment verification and editorial screening are distinct decisions. Editorial screening authorizes posting as a preprint. Display **Preprint · Not peer reviewed** prominently on each posted manuscript version.

Keep the preprint downloadable after external acceptance and publication. Add a **Read published paper** button once an editor verifies a publisher link. Ethioware hosts the reading experience. Zenodo registers the production DataCite DOI under its `10.5281` prefix, and the DOI resolves to Zenodo.

## Repository integration

Paths in the first column point to existing implementation or operating instructions. Names proposed for new files indicate where the work belongs.

| Existing repository component | Journal implementation |
| --- | --- |
| [Homepage](../index.html), [stylesheets](../assets/css/), [site JavaScript](../assets/js/) | Reuse the masthead, logo, navigation, footer, theme, typography, and accessibility states. Load shared assets from root-relative URLs on nested pages. Scope new styling to journal components in `assets/css/journal.css`. Add a Journal entry to site navigation and a link from the homepage publications section. |
| [Apache routing](../.htaccess) | Add explicit internal rewrites for the journal root and named child routes above the generic certificate and extensionless-page rules. Map them to a proposed PHP entry point such as `pages/journal.php`. Support a canonical slashless root, real HTTP 404s for unknown papers, and the existing staging noindex behavior. |
| [Public auth client](../assets/js/public-auth.js), [public configuration](../api/public-config.php), [profile endpoint](../api/profile.php), [public token validation](../api/lib/clerk.php) | Reuse the existing Clerk instance and verified account identity. Extend the shared client only as needed for explicit sign-in and authenticated requests. Key journal records by verified Clerk subject. Keep onboarding separate from general profile preferences and optional marketing consent. |
| [Staff Clerk setup](chatbot-admin-clerk.md), [example configuration](../api/config.example.php) | Follow the restricted staff identity pattern and enforce a journal-specific reviewer grant on the server. Staff access to another tool alone supplies no journal permission. Keep actual keys, staff configuration, and Zenodo credentials in server-managed configuration. |
| [PHP request and database helpers](../api/lib/http.php), [submission helpers](../api/lib/submissions.php), [schema directory](../db/) | Use PHP endpoints under a proposed `api/journal/`, shared logic under the Apache-protected `api/lib/`, MySQL through `ew_db()`, and prepared statements. Add an additive `db/journal.sql` migration. Reuse request IDs, origin checks, rate limits, and transaction patterns. |
| [Research Scholars signup](../research-scholars/schema.sql) | The existing table represents program interest. Give journal users their own verification case and submission history, including students who have never applied to Ethioware. |
| [Privacy policy](../privacy.html), [service worker](../sw.js), [sitemap](../sitemap.xml) | Extend the policy before enabling uploads. Keep private journal pages, authenticated responses, and file previews out of offline caches. Include only publicly posted records in article discovery and sitemap generation. |
| [Deployment guide](DEPLOY.md), [CI workflow](../.github/workflows/ci.yml), [deployment exclusions](../.deployignore) | Ship through the site's GitHub Actions and cPanel workflow. SQL and worker scripts are excluded from web deployment. Apply the migration and install scheduled jobs separately. Keep private storage outside the deployed document root. |

## Public pages and design

Use Elsevier's journal and article hierarchy as the editorial reference. Preserve Ethioware's identity and light/dark presentation. Give the reader a clear path from finding a paper to reading, downloading, or citing it.

| Proposed route under `/ethioware-journal` | Contents and actions |
| --- | --- |
| Root | Journal masthead and scope, search by title, author, or keyword, recent preprints, subject navigation, **Submit your research**, and author guidelines. |
| `/archive` | Paginated results with subject, year, and external publication status filters. Preserve searches and filters in shareable URLs. |
| `/articles/{id}` and `/articles/{id}/versions/{n}` | Stable article and version URLs. Render title, ordered byline, public affiliations, abstract, declarations, posting date, version history, supplements, and license. Offer **Download preprint**, **Cite**, **View on Zenodo**, and the verified publisher link when available. Export BibTeX and RIS for the displayed version. |
| `/about`, `/author-guidelines`, `/policies` | Scope, editorial lead, screening criteria, eligible submissions, formatting, ethics, rights, corrections, withdrawal, and contact. Distinguish acceptance by an external journal from approval to post at Ethioware. |
| `/submit`, `/dashboard`, `/reviewer` | Guided author submission, private author workspace, and restricted editorial workspace. Provide accessible labels, keyboard navigation, actionable validation messages, and usable mobile layouts. |

Render article metadata and abstract in the initial HTML so readers, crawlers, and citation managers can access them. Add canonical URLs and scholarly citation metadata for each public version. Assess the four publications currently linked from the homepage individually. Verify authorship, status, rights, and existing identifiers before listing them or depositing files. Preserve original links and avoid duplicate deposits.

## Account creation and student verification

1. Offer Clerk sign-up, verified email, sign-in, and account recovery through the existing public identity flow. Returning users reuse their account. Journal onboarding asks for full name, high-school name, and a recent transcript.
2. Explain that verification staff need the student's name, school, and academic term. Allow redaction of grades, addresses, student IDs, and other unrelated details. Proposed meaning of “recent” is the current or most recently completed school term.
3. Place the following text immediately above **Continue**, with a working policy link. Record the policy revision and time of the action.

   > By continuing, you consent to Ethioware processing your account information, high-school name, and uploaded transcript to verify your enrollment and manage your journal account, as described in our [Privacy Policy](https://ethioware.org/privacy). Only authorized verification staff can access your transcript.

4. Allow a signed-in student to draft while verification is pending. Anteneh can verify enrollment, request a clearer or more recent document, or decline with a reason. Show the decision and any next action in the dashboard. Enforce verified eligibility at submission on the server.
5. Store transcripts under opaque file identifiers outside `public_html`. Serve staff previews only after a role check and log document access. Use private, no-store responses that override the site's default PDF caching. Exclude verification files and their contents from email, analytics, CRM, logs, manuscript exports, and Zenodo deposits.
6. Extend the existing privacy policy with the journal's collection purpose, authorized access, retention, deletion and guardian contact, and information made public on Zenodo. Proposed retention is 30 days after a verification decision, with a separate expiry for abandoned uploads. Retain the decision, date, and minimum audit record. Set the abandoned-upload period and guardian process before collection begins. Account deletion must trigger private-record cleanup under that policy and explain the separate process for already published scholarly records.

## Submission and editorial workflow

| Stage | Behavior and completion condition |
| --- | --- |
| Draft | Autosave a resumable draft. Capture title, abstract, subject, keywords, ordered authors, affiliations, and corresponding author. Invite internal or external coauthors to confirm authorship. |
| Upload and preview | Accept a manuscript PDF across program subjects and optional supporting files. Show which metadata and files will be public. Validate file type, size, and allowed supplement formats server-side. The current shared JSON/form boundary limits requests to 65,536 bytes. Introduce a bounded multipart upload path with equivalent origin, authentication, and rate checks, and align PHP/cPanel body limits with the published upload limits. |
| Submit | Require verified enrollment, coauthor confirmations, manuscript completeness, originality and authorship declarations, relevant ethics and conflict disclosures, and a publication license. Obtain explicit authorization for public posting on Ethioware and Zenodo. Freeze the submitted version and give the author a receipt, manuscript ID, and dashboard status. |
| Screen | The reviewer checks scope, completeness, declarations, attribution, and suitability for public posting. Record the reviewer, exact version, decision, reason, and time. Available decisions are request revisions, decline, or approve for posting. |
| Revise | Present comments and let the author respond and upload a new revision. Preserve previous submissions and correspondence for comparison. A changed manuscript requires a fresh decision. Notify participants of required actions and link them to their authenticated dashboards. |
| Post | Publish the approved version through Zenodo. Expose the public article and send its URL and DOI once publication is confirmed. Retain a recoverable pending state if the remote operation is interrupted. |
| Maintain | Screen later versions and preserve earlier citations. Authors can report acceptance, supply the publisher DOI or URL, request corrections, or request withdrawal. Keep a dated public notice and stable citation page for a withdrawal under the adopted policy. |

### Reviewer provisioning and credential handoff

Assign **Anteneh Yimmam, Education Lead**, a named restricted staff identity with journal permissions for enrollment verification, editorial decisions, publication, and publisher-link updates. Provide separate **Student verification** and **Manuscript review** queues. Match grants to a verified staff subject and issuer at every privileged endpoint. Record staff actions in an audit history.

At rollout, confirm Anteneh's staff email, provision or reuse his restricted Clerk identity, issue a single-use activation invitation if needed, and deliver the staff sign-in URL and activation details privately. Verify MFA enrollment and test that his account can complete both review workflows. No account, password, invitation, or production credential is included in this plan.

## Persistence and publication

Use journal tables for verification cases and private file references, manuscripts, version snapshots, ordered authors and confirmations, declarations, editorial decisions, publication jobs, external publication links, and audit events. Reference public and staff identities with their respective issuers. Store subject, publication state, and dates in indexed columns for archive filtering. Separate a manuscript's editorial state from its external acceptance/publication status.

Bind each editorial decision and deposition job to an immutable version and its file checksums. Use a transaction to record approval and enqueue one publication job per version. Persist the Zenodo draft identifier, record identifier, version DOI, concept DOI when supplied, and last confirmed state. Use unique constraints and conditional updates to protect against duplicate clicks and concurrent workers.

1. Use an Ethioware-controlled Zenodo account. Configure independent sandbox and production credentials server-side. Use the sandbox for rehearsals with synthetic data. Its test prefix is `10.5072`.
2. Deposit only the approved preprint, selected supplements, and author-approved public metadata and license. Persist Zenodo's actual identifiers. If a call times out, reconcile the existing deposit before retrying. Route ambiguous outcomes to the reviewer for reconciliation.
3. On confirmed publication, expose the production version DOI as a resolver link to Zenodo and publish the Ethioware article URL. Use the returned DOI verbatim. Link subsequent approved releases through Zenodo versioning and offer version-specific citations.
4. When Anteneh confirms external acceptance, display **Accepted by [journal]**. When a publisher URL or DOI is verified, show **Read published paper**, identify the publisher's citation separately, and retain **Download preprint** for the deposited version.

Implementation references: [Zenodo deposition API, authentication, and sandbox](https://developers.zenodo.org/), [Zenodo DOI registration](https://help.zenodo.org/docs/deposit/describe-records/reserve-doi/).

## Delivery sequence and acceptance

1. **Build the reading experience.** Add explicit Apache routes, shared site navigation, public templates, search, archive, and article views. Check direct visits, keyboard navigation, mobile layout, theme contrast, empty results, and missing articles. Regression-check a certificate short URL and the homepage articles link.
2. **Add eligibility and private storage.** Apply the schema on staging, configure private storage and scheduled cleanup, and implement authentication, onboarding, consent recording, and verification. Test with synthetic transcripts. Verify an unrelated student cannot read another student's case or drafts and a public Clerk session cannot perform staff actions.
3. **Build submission and review.** Exercise draft → submit → request revisions → resubmit → approve. Test pending verification, missing declarations, duplicate submits, interrupted uploads, unauthorized file access, notification retries, and immutable approved versions.
4. **Integrate Zenodo and publication updates.** Test a sandbox deposit, timeout recovery without a duplicate record, a second version, citation export, and publisher-link verification. Verify that an anonymous reader can download the original preprint after the external publication link is added.
5. **Roll out through the existing repository.** Run `npm test`, `npm run check:js`, existing CI checks, and journal-specific PHP, database, and browser checks. Extend CI coverage to new paths. Back up the database, apply the additive migration, provision private files and workers outside the document root, configure production secrets, and enable submissions after the privacy wording and reviewer account are ready. Verify routing and access on cPanel. If submission or deposition fails, pause intake or the publishing worker independently while keeping posted articles readable.

### Decisions and inputs for launch

The route, high-school eligibility, transcript requirement, consent notice, named editorial reviewer, downloadable preprints, publisher button, Zenodo DOI destination, and Elsevier-inspired design are agreed. The following operational details remain open:

- Anteneh's verified staff email and private activation handoff.
- Ethioware-controlled Zenodo production account, token, and author-facing license choice.
- Approval of transcript recency, retention and abandoned-upload expiry, guardian process, and journal-specific policy wording.
- Supported submission languages, upload limits and supplement formats, and rights/status checks for the four existing homepage publications.
