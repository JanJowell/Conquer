# Checkpoint recording beyond the pilot

## Scope and configuration

Released November 19, 2026; the additional-category phone check was confirmed
by the user on November 20. This completes the beyond-pilot rollout acceptance.
This is a dated release record, reconciled December 7, not a fresh inspection of
live settings. The newer scanner retry fix has a separate pending phone check,
as described below.

```dotenv
CHECKPOINT_SCANNING_ENABLED=true
CHECKPOINT_SCANNING_SCOPE=eligible
```

`enabled=false` still stops recording globally. The default scope is `pilot`,
which retains the existing exact event/category-ID requirement. `eligible` removes
only that rollout restriction; it does not grant access to every event. Unknown
scope values fail closed. Request payloads cannot choose the server's scope.
Pilot IDs may remain configured for a quick rollback to `scope=pilot`.

The existing `CheckpointRecordingPilot` service name is retained to avoid changing
its integration points. It now validates the rollout scope as well as the switch.
The recorder continues to enforce the full authorization and eligibility rules.

## Unchanged requirements

- Verified, active Admin or the currently assigned Event Manager, using a valid
  scanner login. This does not introduce marshal accounts or multi-device login.
- Explicitly approved original event with a live stored status, and an available
  category belonging to it. Drafts, revision copies and unapproved legacy events
  are not promoted by this setting.
- Valid saved drawn course, matching active permanent checkpoint identities and
  a current plan. An uploaded image alone cannot identify checkpoint stations.
- For a new visit: actual category start, checked-in registration, assigned BIB,
  matching signed QR and no existing finish or official result.
- Server timestamps, one visit per registration/checkpoint, exact-UUID retry
  acknowledgement and frozen-plan change protection. Existing authorized retries
  remain acknowledgements of history rather than new visits.
- Checkpoint visits do not change registration/payment status, create results or
  certificates, send notifications, or call the finish endpoint/offline queue.

The selector's `scan_recording_available=false` is intentionally unchanged; the
current scanner uses the separate recording-plan endpoint to authorize capture.
No request/response contract, schema, lock order or finish implementation changed.

## Focused verification

280 tests / 1,643 assertions passed using SQLite in memory: rollout policy,
checkpoint recording, staff selector and finish-scanner workflow. The main
recording regressions now exercise `eligible` scope; pilot-only regressions keep
explicit `pilot` scope. New checks cover two events, another category without any
pilot IDs, duplicate/retry safety, rollback and a transactional shutdown.

These are computer-based tests, not a new real-device or MySQL concurrency run.
Existing locking and database uniqueness constraints were not changed.

## Bounded release and acceptance

The November 19 web deployment
`d4937132-7310-4308-b673-7b4b11795001` reached SUCCESS. Deployed source and cached
`eligible` scope were verified. Only the web service was deployed for this change;
pilot IDs were retained for rollback, the archive activation boundary was
preserved, and worker, scheduler and database deployments were unchanged.
Read-only checks verified 90 already-applied migrations, no pending migrations,
unchanged business records, public health and event discovery. No schema change,
data backfill or scanner contract change was required.

The release-day readiness check found only the original pilot category. That
temporary acceptance gap was closed on November 20: the user selected the
different event `hehe` / `3K Open`, reported successful server-confirmed visits at
Checkpoint 1 and Checkpoint 2, and confirmed both in the web history. This is
user-reported phone/browser evidence, separate from the automated tests above.
See the [checkpoint history guide](checkpoint-history-guide.md) and
[recording API contract](checkpoint-recording-api.md) for the operating flow.

### Separate scanner follow-up

The later scanner retry fix at commit `bba5c77` preserves the original uncertain
payload and UUID after subsequent eligibility denials, while blocking new capture.
The scanner-side handoff reports 213 passing tests and an already-built regular
APK containing that fix. Its installation and phone verification are not yet
confirmed. This does not reopen the completed beyond-pilot rollout, and no
additional APK build is needed merely to update this release record.

An unconfirmed attempt must be resolved before updating or restarting the scanner:
retry information remains memory-only. Install an update without uninstalling or
clearing app data; avoid deliberately disrupting a real participant's scan to test
an uncertain retry.

## Rollback

If needed, restore `CHECKPOINT_SCANNING_SCOPE=pilot` with its existing configured
IDs, or disable the master switch, then refresh the deployed configuration.
Rollback does not delete checkpoint history or require restoring the database.
