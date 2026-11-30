# Scheduled notification recovery release

Prepared: 2026-10-25. Reviewed and deployed: **2026-12-01 (Asia/Manila)**.
Status: **deployed; one authorized private test accepted by Firebase and confirmed
by the user in both the phone notification and participant-app notification list.**

## December 1 release result

- Web deployment: `ade12983-d34e-4939-abf6-0dcb7df92afc` (SUCCESS).
- Scheduler deployment: `e92a79a8-6827-409d-85bf-b28883b72b2a` (SUCCESS).
- Each service used its own previously deployed baseline plus the scoped
  notification overlay. Worker and MySQL deployments were unchanged.
- Existing credentials, feature settings, the fixed archive activation boundary,
  local `.env`, Git HEAD and index were preserved. No APK was built.
- All **92 migrations** were already applied. No schema change was needed.
  The existing startup hook's certificate preview found zero changes.
- Read-only preflight found no active pending scheduled or unscheduled notices,
  no queued jobs, and four inactive unsent notices. Those four were left alone.
- Before the private test, live checks confirmed unchanged records across 15
  event/history/notification tables, public health HTTP 200, exact web runtime
  source hashes and successful rendering of the notification index/show/edit
  views. No login, audit write or sender command was used for those checks.
- Private test notification **36** targeted one explicitly authorized account.
  An outbound guard restricted FCM requests to that account's saved tokens and
  blocked redirects, topics and conditions. Firebase accepted one device. The
  user then confirmed both phone and in-app display; this is user-reported
  device evidence, not an independently observed phone session.
- No historical notice was reactivated, repaired or resent. Existing notices
  were unchanged by the private test. Temporary SSH keys were revoked and only
  their generated temporary files were removed.

The release also corrects recipient selection in the Admin/scheduled delivery
path: a non-null `target_user_id` takes precedence over the audience, including
on retries. A private notice with no saved device must never fall back to other
audience members. Five isolated regressions reproduced the old problem before
the correction and passed afterward.

## Scope

- Retry a rejected Firebase OAuth access token once per delivery batch.
- Pause scheduled/admin-managed notifications on persistent authentication, permission, or missing/invalid configuration errors. Preserve an empty `sent_at` and show recovery instructions in the admin interface.
- Keep temporary delivery failures pending. Record accepted-device token hashes so sequential retries of an unchanged message and audience skip recorded acceptances.
- Exclude internal delivery bookkeeping from FCM payloads and participant API responses. Do not log raw provider responses or credential exceptions.
- Remove device tokens only when Firebase explicitly reports `UNREGISTERED`.

This uses the existing notification `data` JSON field. No migration, new environment variable, credential rotation, or Flutter rebuild is required for this change.

## Verification

- December 1 focused notification/achievement checks: **36 passed, 290 assertions**.
- Scoped Pint formatting and Git whitespace checks passed. Live compiled Blade
  rendering passed for notification index, show, edit and the recovery message.
- Scheduler tests use an in-memory database, simulated HTTP, and an ephemeral test-only RSA key. No live delivery is needed for these tests.
- Historical October 25 validation: full suite 436 passed, 2 skipped, 2,639
  assertions; scheduler suite 29 passed, 248 assertions. The full suite was not
  repeated merely to release this scoped correction.

## Completed release checks

- [x] Review the exact source overlay; exclude `.env`, service-account JSON, private backup/recovery notes, operational scripts, and unrelated local work.
- [x] Through authorized read-only production access, inventory active unsent scheduled notifications: due now versus future, audience, and whether `target_user_id` is populated. Do not print message bodies, email addresses, or device tokens.
- [x] Review pending deliveries: none at the snapshot below. Recheck if release is delayed or notifications are created in the meantime. Do not run `notifications:send-scheduled` merely to inspect the queue: it sends messages. Do not automatically reactivate or resend historical records.
- [x] Verify the release revisions and deployment hooks. No pending migrations or startup certificate changes were found.
- [x] Update web and scheduler. Leave the worker unchanged: no application queued push job uses this delivery path, and no queued job was pending.
- [x] Check public health and render the Admin notification pages after deployment.
- [x] Obtain explicit recipient authorization, send one private account-targeted test and record the user's phone and in-app confirmation.

### Historical production queue snapshot (October 25)

Checked on 2026-10-25 at 07:00:29 UTC (15:00:29 Asia/Manila), through the existing web deployment `40108ffc-30d9-442e-945f-7dba53169675`. Runtime project, environment, and service identities were checked before querying. Database reads ran inside a MySQL read-only transaction, which was rolled back afterward.

- Active unsent scheduled: **0** (due: **0**, future: **0**, individually targeted: **0**).
- Inactive unsent scheduled: **0**.
- Active unsent without a schedule: **0**.
- No message bodies, email addresses, credential values, or device tokens were emitted.
- Temporary SSH access was revoked; the registry subsequently reported no registered keys. Temporary private/public keys, public discovery copy, and known-hosts files were removed.

This October 25 snapshot is historical, not a guarantee that the queue remains
empty. No notification, application write or deployment occurred during that
inspection. The separate December 1 release and authorized private test are
recorded above. This document does not authorize any further delivery or replay.

## Recovery and limits

After correcting a paused notification's configuration, edit it, enable Active, and choose a future schedule. For an immediate retry, clear its schedule, save, then choose Send now. Keep the message and audience unchanged to preserve recorded acceptance checks.

The state persistence and recovery interface in this patch apply to the admin delivery path used by the scheduler. Other direct callers of the Firebase service do not automatically acquire this persisted recovery workflow.

This is not an exactly-once guarantee: overlapping sends, a process crash before saving acceptance, or an uncertain network outcome can still cause duplicate delivery. Provider acceptance does not establish receipt on a phone. Existing zero-device and other terminal-processing semantics remain unchanged.

Previously misclassified sent records are not automatically repaired or resent. Review those individually. If a rollback is needed, remember that old code does not understand the new delivery bookkeeping; review pending partial deliveries before permitting it to process them.
