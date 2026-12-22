# Chatbot: how it works and how to switch it on

Updated 2026-12-22. This replaces the implementation parts of `CHATBOT_SPEC.md` and the task list in `chatbot-production-plan.md`.

## How a question is answered

| Step | Website (`chatbot/api/`) | LMS (`lms/app/lib/Assistant.php`) |
| --- | --- | --- |
| 1 | Partnership, sponsorship, donation and investment questions ask for a name and email first | Not applicable |
| 2 | A reviewed answer from `answers.php`, word for word | The matching Help centre entry, filled in for that learner |
| 3 | Gemini, only if a key is set, using `chatbot/knowledge/*.md` | Gemini, only if a key is set, using the Help centre entries |
| 4 | Up to three close questions, or a contact form | Up to three close questions, or the private "Ask for help" form |

Without a Gemini key, step 3 is skipped and everything else works.

Prices are never quoted. A generated reply that states an amount or says something is free is replaced (website) or dropped (LMS).

## Before adding a Gemini key

Google's [Gemini API terms](https://ai.google.dev/gemini-api/terms) (read 2026-12-22, effective 2026-03-23) do not allow the API in a service directed at, or likely to be used by, people under 18. This applies to free and paid use. Today:

- [ ] `apply.html` accepts applicants in Grade 11 and Grade 12.
- [ ] `research-scholars/index.html` describes the program as being for Ethiopian high schoolers.
- [ ] The journal requires authors to be high-school students.

Decide who the programs are for, make the pages say so, and only then add a key. The assistants already refuse to send a message to Gemini when the writer states an age below 18, but most people never state one.

If people in the EEA, Switzerland or the UK can use the site, Google also requires a paid plan. On the free plan, Google may use what it receives to improve its products, and people may read it. Emails, phone numbers and known names are removed first; that is not a guarantee.

## Switch on the website chatbot

1. Import missing tables in the order given in `DEPLOY.md` section 5.1. The chatbot needs `db/applications.sql`, `db/chatbot.sql` and `db/reliability-auth.sql` (for `request_limits`).
2. Deploy. The chat button stays hidden.
3. On the server, merge the new settings from `chatbot/config.example.php` into `chatbot/config.php`. Replace any `gemini-2.5-flash` model name; Google retired it on 2026-12-01.
4. Set `CHATBOT_LEAD_EMAIL`, then set `CHATBOT_ENABLED` to `true`.
5. Open the site in a new private window and check:
   - "How do I apply?" gives an answer and an application button.
   - "What is photosynthesis?" opens the contact form. Send it and confirm the email arrives at `CHATBOT_LEAD_EMAIL`.
   - `https://ethioware.org/chatbot/knowledge/00-org.md` returns 403.

To take it down, set `CHATBOT_ENABLED` to `false`. Browsers that already have the button open get a message with the email address instead of an answer.

## Switch on the LMS assistant

It is on as soon as the LMS is deployed, for signed-in learners. The assistant adds no tables of its own, but it ships with the rest of the current LMS code: a database created from an earlier `lms/db/schema.sql` must be upgraded by hand first, because `migrate` skips it ([LMS deploy notes](../lms/docs/DEPLOY.md), section 7). `LMS_ASSISTANT_ENABLED` set to `false` hides it. `LMS_GEMINI_API_KEY` adds Gemini, under the same conditions as above.

## Keep the answers right

- **Website:** edit `chatbot/api/answers.php` and keep `chatbot/knowledge/*.md` in step. Run `php ci/chatbot-content-test.php`; it fails if a listed question reaches the wrong answer or an answer states a price.
- **LMS:** staff edit entries under Inbox, Help centre entries. New entries are matched on their question, so write it the way a learner would ask it.
- `AnswerMatcher.php` exists in both apps. Change both copies; CI checks that they match.

See which website questions had no answer:

```sql
SELECT e.created_at, e.session_id FROM chatbot_events e
WHERE e.event = 'message' AND e.detail = 'unanswered' ORDER BY e.id DESC LIMIT 50;
```

The transcripts are on the chatbot dashboard. In the LMS, `lms_faq_events` rows with `event = 'asked'` and no `faq_entry_id` count unanswered questions; the text is not stored.

## Stored data and deletion requests

The website keeps transcripts, contact details and IP addresses with no end date, as `/privacy` says. When someone asks for deletion, find their conversation on the dashboard, confirm the request came from that email address, then run this with the session id:

```sql
DELETE FROM chatbot_events WHERE session_id = 'SESSION-ID';
DELETE FROM chatbot_conversations WHERE session_id = 'SESSION-ID';
DELETE FROM chatbot_leads WHERE session_id = 'SESSION-ID';
```

Backups keep a copy until they are rotated.

## Limits

| Limit | Value | Where |
| --- | --- | --- |
| Website messages per conversation | 40 | `chat.php` |
| Website requests per network address per 15 minutes | 120 | `chat.php` |
| Website Gemini calls per day, all visitors / per address | 200 / 60 | `CHATBOT_AI_DAILY_CAP`, `CHATBOT_AI_DAILY_CAP_PER_IP` |
| LMS questions per learner per 10 minutes | 40 | `Assistant.php` |
| LMS Gemini calls per day, all learners / per learner | 200 / 20 | `Assistant.php` |

Lead emails use the host's `mail()` without retries. If one fails, the error log says so and the lead is still on the dashboard.
