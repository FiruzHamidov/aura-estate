# Owner call control (web phase)

User-approved rules: a manually recorded `connected` conversation starts a normal cycle: white before day 5, yellow from day 5, red from day 10, reassignment at day 13. A received object is immediately red and has only 3 days before the next reassignment. Failed attempts
are retained without extending the deadline. No telephony integration or backdating.

## Access and interface

`/profile/crm/owner-calls` uses `/api/crm/owner-calls`, `/statistics`,
`/{property}/history` and POST `/{property}`. Responsible agents see their objects;
ROP sees assigned groups, branch directors their branch, administrators all.
Internal listing permission and active account are required. Presentation mode
hides the data. Buy, My Listings, report rows/cards, favorites and Top 50 use the same server-projected control. Employees may see the color on other accessible objects; `can_record=false` prevents a misleading CRM link. Recording/history/contact access remains scoped. Guests, clients and presentation mode receive no control metadata.

The POST includes a UUID `request_id`, the expected `responsible_agent_id`, one of
`connected`, `no_answer`, `callback`, `invalid_number`, and a 3–2000 character note.
Ownership and scope are rechecked under the existing property write lock. Retrying
the same payload is idempotent; a changed owner or reused key with changed data
is rejected. A connected call clears the received/red state.

## Assignment

Only another active agent/MOP with internal listing access and no currently overdue objects may receive an object. Prefer the same group, then another group in the same branch, then another branch. Within a tier, sort by received transfers, active workload and user ID. Historical losses do not permanently exclude an agent. Previous unsuccessful owners in the current chain are excluded until a successful conversation starts a new chain. Responsibility and the object's branch/group move together; the original author is preserved.

One violation is recorded per object/responsible/deadline (10 days normally, 3 days after receipt). An overdue period corrected during grace remains a violation. No candidate: keep responsibility, notify scoped management, retry.

## Release requirements

- Apply migration `2026_12_02_140000_create_property_owner_calls.php` before
  enabling the web page or scheduler command.
- Deploy the API support for `GET /api/properties?public_catalog=1` before the
  web catalog update. This mode preserves the public inventory and public card
  fields while adding call controls only for authorized employees. Personalized catalog responses use `Cache-Control: private, no-store`.
- Migration `2026_12_03_140000_shorten_received_owner_call_deadlines.php` shortens active received deadlines to assignment time + 3 days, preserving elapsed time.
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
group/branch priority, repeated transfers, warning state, notifications outbox and statistics.
`NotificationFeatureTest` covers in-app creation and push queue dispatch.
Web component tests exercise the real CRM layout, mobile/desktop widths,
Chromium/WebKit, buy/my-listing colors, client concealment and save retries.
No production objects or notifications were used for tests.

Android and iOS changes are checkpointed separately and deferred at the user's
request. Website and backend releases are authorized separately from the deferred mobile apps.
