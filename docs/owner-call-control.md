# Owner call control (web phase)

User-approved rules: a manually recorded `connected` conversation starts 10 days;
then the property is overdue for 3 more days before reassignment. Failed attempts
are retained without extending the deadline. No telephony integration or backdating.

## Access and interface

`/profile/crm/owner-calls` uses `/api/crm/owner-calls`, `/statistics`,
`/{property}/history` and POST `/{property}`. Responsible agents see their objects;
ROP sees assigned groups, branch directors their branch, administrators all.
Internal listing permission and active account are required. Presentation mode
hides the data. Buy and My Listings cards use the same server-projected control.

The POST includes a UUID `request_id`, the expected `responsible_agent_id`, one of
`connected`, `no_answer`, `callback`, `invalid_number`, and a 3–2000 character note.
Ownership and scope are rechecked under the existing property write lock. Retrying
the same payload is idempotent; a changed owner or reused key with changed data
is rejected. A connected call clears the received/yellow state.

## Assignment

Only another active agent/MOP with internal listing access in the same group and
branch can receive an object. Prefer candidates with no current overdue objects
and no previous losses. If none exist, rank by cumulative missed deadlines, then
received transfers, active workload, and user ID. One violation is recorded per
object/responsible/deadline. An overdue period corrected during grace remains a
violation. No candidate: keep responsibility, notify scoped management, retry.

## Release requirements (not executed by this task)

- Apply migration `2026_12_02_140000_create_property_owner_calls.php` before
  enabling the web page or scheduler command.
- Deploy the API support for `GET /api/properties?public_catalog=1` before the
  web catalog update. This mode preserves the public inventory and public card
  fields while adding call controls only for the responsible agent and scoped
  management. Personalized catalog responses use `Cache-Control: private, no-store`.
- Existing Laravel scheduler must run every minute. It invokes
  `properties:process-owner-calls` with overlap protection.
- Existing notification queue workers and Firebase configuration must be active
  for push. In-app notifications and durable delivery notices are also created.
- First scheduler run initializes existing eligible objects with a fresh 10-day
  interval; it does not penalize them for historic missing logs.
- Property saves initialize/reconcile control; the scheduler also reconciles the
  inventory before evaluating candidates. Closed/sold objects are excluded.
- Dates are stored using the application/database time convention and emitted as
  ISO timestamps. The web page displays browser-local time and refreshes once
  per minute. Transfers occur on the first successful scheduled check after
  the deadline, not as an exact-second guarantee.

## Verification

`OwnerCallControlTest` exercises boundaries, retries, scope, HTTP routes,
assignment/fallback, yellow state, notifications outbox and statistics.
`NotificationFeatureTest` covers in-app creation and push queue dispatch.
Web component tests exercise the real CRM layout, mobile/desktop widths,
Chromium/WebKit, buy/my-listing colors, client concealment and save retries.
No production objects or notifications were used for tests.

Android and iOS changes are checkpointed separately and deferred at the user's
request. No remote push or deployment is part of this web phase.
