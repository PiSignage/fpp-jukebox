# Jukebox regression tests

This is a development-only test harness. It is not needed by the FPP plugin at
runtime. Do not run the installation/uninstallation scripts as part of tests
or point tests at an actual FPP installation.

## Requirements

- PHP 8.1 or newer with the extensions required by PHPUnit 10 (including DOM,
  mbstring, XML and XMLWriter), PDO SQLite and SQLite3, `proc_open` enabled and
  `allow_url_fopen` enabled.
- Composer 2.
- Node.js 20 or newer.
- A development machine with permission to start PHP's built-in HTTP server on
  ephemeral loopback ports. The sandbox supports Windows and Linux; macOS/WSL
  are also suitable development environments.

From the repository root:

```sh
composer install
composer run-script --timeout=0 test
npm test
```

Node uses its built-in test runner and has no npm dependencies to install.
Composer creates local development dependencies under `vendor/`; they are
ignored by Git. These dependencies are not required or installed on FPP.
The regression harness does not require FPP. Composer resolves the development
dependencies from the committed composer.lock. Windows
PowerShell users can use npm.cmd test when npm.ps1 is blocked. The suite may
take more than five minutes on Windows, hence the disabled Composer timeout.

## How isolation works

### PHP

`ApiSandbox` starts two PHP servers bound only to random loopback ports:
one for the actual plugin handlers and one fake FPP API. Each test gets its
own temporary media, configuration, queue, statistics, lockout and lock
directory. The FPP plugin route adapter uses the actual
`getEndpointsfppJukebox()` registration and provides FPP's JSON helper.
HTTP requests use the actual registered endpoint functions, including JSON
request bodies, real HTTP status codes and the actual playback verification loop.

The copy of `api.php` in the temporary directory redirects the hard-coded
FPP origin to the mock and redirects calls to `date()` and `time()` to a
controllable test clock. The original tracked file is never changed. The
clock is set to Europe/London in the test server; tests can change the
instant using `setClock()`. Verification timing uses a request-local virtual
monotonic clock, while actual HTTP communication and concurrency barriers
retain real timeouts.
If production introduces new external dependencies, extend the harness before
testing them.

FPP responses are scripted in request order. The mock records raw request
targets (e.g. the exact percent-encoded filename), including unexpected
requests, and returns HTTP 500 if the method or path does not match.
Assert both outcomes and the complete request log in playback tests.
No test uses actual FPP media or configuration. Both servers are stopped and
temporary files removed in teardown, including startup failures.

This runner tests the plugin API, not FPP's own request parsing or player
implementation; version-specific encoding and playback behaviour still need
real FPP validation. Do not interpret mock success as proof of that behaviour.

### JavaScript

`createBrowserHarness()` loads the full production `www/js/jukebox.js` into
a fresh Node VM context. It provides scripted Fetch responses, stub document
elements, captured console messages and a deterministic clock for Date and
timers. It does not contact FPP or require Chromium. Each context represents
an independent tablet; tests can inspect state using `run()`, move the
clock with `clock.advance(ms)`, and flush asynchronous callbacks using
`await settle()`.

The harness scripts the current idle bootstrap requests automatically,
and records all subsequent Fetch calls. Use `expect()` to script them and
`assertConsumed()` at the end of each test to detect unexpected requests.
Fake timers fire synchronously when advanced; await `settle()` between
advances when timer callbacks schedule asynchronous work. DOM stubs are
deliberately minimal. This is not a browser rendering test; physical touchscreen and FPP checks
remain necessary. The multi-tablet tests may also use a shared scripted server.

## Stage 2 smoke tests

- Read isolated configuration and confirm default merging.
- Verify scheduled status with scripted idle/playing FPP responses.
- Read/clear an isolated queue.
- Start a simple sequence, verify playback and record statistics.
- Load JavaScript, isolate browser state, share status requests, recover from
  a failed request, and advance deterministic timers.

The stage sections below record how the suite evolved. Later stages extend
these smoke tests; Stage 6 records release validation and CI setup.

## Stage 3.1 configuration regression tests

The API and administration page now load defaults and saved settings through
`config/config.php`. The test sandbox copies that helper alongside the API.
`ConfigurationTest.php` exercises the API using real temporary config files:
missing/invalid JSON, legacy titles, explicit empty lists, ordered lists,
nested settings, malformed containers and preservation of saved values.

The JSON example and installer fallback are checked by Node tests without
running the installer. The three default definitions are checked for
equivalence; the default inactive schedule is 18:00–20:00, matching the
previous API/admin defaults.

A malformed saved file is not overwritten by loading it. Invalid list
containers become empty lists; valid list contents remain untouched.
Validation of individual schedule rows and schedule transitions is covered
in Stage 3.2/3.3, not this stage.

Windows PowerShell users can run `npm.cmd test` instead of `npm test`
if script execution is disabled.

## Stage 3.2 scheduling logic

`SchedulingTest.php` checks the actual status and play API routes with
controlled local time: normal, overnight, multiple, overlapping and all-day
windows; inclusive opening and exclusive closing; malformed rows, manual
enable/disable, no FPP request outside scheduled hours, and UK daylight
saving transitions. The test clock uses Europe/London, but production
continues to use the FPP device's configured PHP timezone.

`ScheduleFormTest.php` checks the shared schedule validation/form helpers
directly. Saving or displaying an empty schedule list no longer invents an
evening window. An enabled schedule without valid rows remains closed, and
the admin is allowed to remove the last row. Invalid rows are skipped;
individual schedules with equal valid start/end values remain all-day
windows. No queue progression changes are included in Stage 3.2.

## Stage 3.3 scheduled queue progression

`ScheduledQueueTest.php` exercises FIFO playback, resumed background sequences
and playlists, active playback, overnight queues, manual disable, and closing
at a boundary. An optional `clock` value in a mock FPP response moves the
sandbox wall clock during the request, so the test can prove the server
rechecks availability before dequeuing.

The touchscreen sends `{"onlyIfUnavailable":true}` with automatic
`/queue/clear` requests. The API checks availability under the playback lock;
a stale closing request cannot discard a new window's queue. Manual admin
queue clearing remains unconditional. Closure responses from `/queue/next`
explicitly report availability and queue length.

`scheduled-queue.test.cjs` tests the full touchscreen script using simulated
screens, status requests and timers: in-hours progression, recognition of
playback from idle, schedule closure during playback or queue requests, an
initial closed connection, lockout expiry, draining an idle queue and reopening.
Real FPP playback and the reported filename compatibility issues still need
further testing in later stages.

## Stage 4.1 playback filenames

`PlaybackFilenameTest.php` drives both immediate and queued playback with
the same literal content IDs. The mock FPP server checks exact request
targets, including spaces, repeated spaces, plus, percent escapes, reserved
characters, apostrophes and UTF-8. It also checks sequence extensions
(already present, uppercase and repeated literal suffixes), unchanged video
extensions, playback verification and statistics. Invalid selection paths
and types are rejected; an invalid queued filename is retained.

Both routes use one URL builder and encode the complete filename exactly
once with `rawurlencode`. Administration preserves the literal filename
rather than trimming it. The tests deliberately do not treat a literal
`%20` in a name as a space.

`playback-filenames.test.cjs` also verifies that touchscreen selection
requests preserve literal IDs in JSON, without changing the active song
when queueing another.

The scripted FPP server does not implement FPP's own URL decoding:
these tests establish what the plugin sends, not that every FPP release
accepts that encoding. Test against real FPP versions before release,
especially where earlier versions required different space encoding.

## Stage 4.2 background playback modes

`BackgroundPlaybackTest.php` exercises 16 combinations: no background,
background sequence, playlist or video; sequence or video guest content;
queueing enabled or disabled. Each case runs actual API routes against
scripted FPP responses, using filenames with spaces. It checks the exact
FPP requests, no unnecessary stops, immediate selection, replacement of
guest playback, FIFO advancement, preservation of waiting entries while
a guest selection is still active, empty queue and recorded play counts.

The command policy is intentionally unchanged:

| Configured background | Guest sequence | Guest video |
| --- | --- | --- |
| None (including a blank playlist selection) | Playlist start | Insert Playlist Immediate |
| Sequence | Playlist start | Insert Playlist Immediate |
| Playlist | Insert Playlist Immediate | Insert Playlist Immediate |
| Video | Playlist start | Insert Playlist Immediate |

Only inserted content needs the explicit stop before replacement when
queueing is disabled and a guest item (not the background) is playing.
Seven additional video status cases verify actual media filenames, full
paths, missing playlist names, a different guest video, stopped media,
stale idle status and non-media status.

The status API now returns a boolean `backgroundPlaying` from the same
classifier used by the API's playback and queue logic. The touchscreen
uses it for initial recovery and playback monitoring, retaining its
older playlist/sequence fallback when the field is absent.
`background-playback.test.cjs` checks recovery, legacy status responses,
and queue progression on background resumption.

The scripted FPP server models resumption and command responses; it
does not run real FPP playback, guarantee background resumption, or
validate the precise stop/insert semantics on different FPP versions.
Those checks require a device. In particular, direct sequence starts
retain the existing behaviour with standalone sequence/video backgrounds.

## Stage 4.3 playback verification and recovery

`PlaybackRecoveryTest.php` covers rejected start and stop commands,
invalid or unavailable FPP status, delayed verification, contradictory
filenames, video media state, verification timeouts, lockout release,
play counts and queue restoration/retry. An HTTP 503 or invalid status
is no longer interpreted as idle: status and status-dependent playback
requests return a temporary error without starting/stopping playback or
removing queued items. Direct starts with queueing disabled retain their
existing intentional replacement behaviour.

The status endpoint also provides `contentFilename` (the same reported
filename used by server verification). The browser checks the requested
content ID rather than treating any playlist change as proof of playback.
`playback-recovery.test.cjs` tests status recovery, actual video filenames,
same-name playback, and a five-second retry when queue-next returns 503.
A failed playback command (400) is not automatically retried indefinitely;
its restored queue entry can be removed by the administrator or retried by
another legitimate queue advance.

The test-only API copy adapts `microtime(true)` and `usleep` to a
request-local virtual verification clock. This keeps the production
three-second verification budget and 250-millisecond polling interval
while allowing timeout tests to execute without real sleeps. Network
delays and device playback duration still require real-device testing.

A verification failure cannot establish that FPP will never start a
previously accepted command later. Queue restoration retains the existing
behaviour; real-device testing remains important for that edge case.

If Composer's default five-minute script limit is reached, use
`composer run-script --timeout=0 test` or run PHPUnit directly
(`vendor\\bin\\phpunit.bat` on Windows).

## Stage 5.1 queue integrity

`QueueIntegrityTest.php` covers queue limits (including minimum one),
duplicate policy, exact FIFO positions, removal, idempotent clear,
invalid indexes, stale admin removal, a disabled queue, and corrupted
queue data. A waiting queue takes priority even when FPP is briefly idle
or playing background content; a newly accepted selection returns
`startQueue: true` so the touchscreen requests the oldest waiting item.
A full queue still rejects new entries in that interval.

Queue-next rechecks queue enablement after the FPP status request.
At Stage 5.1, disabling queueing retained waiting entries without starting
them. Stage 5.2 replaced this policy: disabling now clears waiting entries.
Closing the jukebox or its schedule also discards waiting entries.

Admin removal accepts a nonnegative JSON integer index and optionally
`expectedSequence`. A changed item at the position returns HTTP 409
without removing the wrong song. The admin page sends the expected ID
and refreshes the list after a conflict.

Queue reads reject invalid JSON and non-list roots rather than silently
overwriting them. Explicit admin clear can reset corrupted data. Queue
writes use a same-directory temporary file and rename, with test-only
fault injection to check that a failed replacement preserves the
original bytes. A malformed waiting entry is retained on playback error.
Filesystem-specific atomic replacement behaviour must still be checked
on the target device.

`queue-integrity.test.cjs` covers the idle-gap FIFO handoff, remote guest
selection detection, preserving active Now Playing state, and queue-full
button feedback. As before, a permanently failing waiting item may require
admin removal; there is no automatic unbounded retry of rejected commands.
Concurrent HTTP requests and full multi-tablet recovery are later stages.

## Stage 5.2 concurrent requests and queue disable

`PlaybackConcurrencyTest.php` uses two independent PHP HTTP server
processes against the same sandbox files and actual production playback
lock. Worker A makes a real FPP HTTP request and pauses at a test-only
one-shot response barrier; worker B makes overlapping HTTP requests
before A is released. No reliance on random sleeps or a single-threaded
server's request serialization. The harness works with separate processes
on Windows or Linux and times out/release-cleans a stalled barrier.

The cases cover simultaneous direct plays, duplicate queue requests,
last-slot contention, simultaneous queue-next, admin remove/clear/reset
and settings saves, shared lockout, command/verification failure and a
schedule closing during overlap. Busy mutations now return HTTP 503
so queue-next contention can use the existing bounded-delay retry path.
The statistics reset shares the playback lock; SQLite schema initialization
and legacy JSON import use a transaction, and initialized-database readers
do not take a migration write lock. Statistics counters and recorded activity
are written transactionally; queue, configuration and lockout snapshots still
use the atomic JSON writer. The queue-specific fault injection still exercises
actual rename on the success path. Storage tests cover earlier development
SQLite migration, reinstall preservation and protection against conflicting
history.

The queue-disable policy supersedes Stage 5.1's retained-list behaviour:
saving settings with queueing disabled clears waiting items, without
stopping active media. A delayed queue-next also clears disabled entries.
Re-enabling clears any stale legacy entries first. If clearing fails,
queueing remains disabled and the admin sees an error; it cannot be
re-enabled until clearing succeeds. A busy settings save is rejected
without modifying settings or queue; retry after the pending playback
request returns. The isolated test-only admin/save route calls the
same helper used by the real administration form.

`playback-concurrency.test.cjs` checks a local in-flight selection guard
against rapid same/different song taps and confirms that a busy response
releases it. The cross-device lock is still authoritative. Full live
multi-tablet synchronisation remains Stage 5.3.

The test-only API source adapter normalises checkout line endings before
injecting the response barrier. `ApiSourceAdapterTest.php` verifies both
LF and CRLF versions of the actual API source without starting a server.

## Stage 5.3 multi-tablet synchronisation

`multi-tablet.test.cjs` runs independent VM touchscreen clients against a
shared deterministic simulated server. It covers remote playback discovery,
competing queue advances and FIFO recovery, reload, shared lockout expiry
and temporary failure, reconnect, administrator queue changes and
schedule close/reopen. Additional delayed-response tests cover stale queue
snapshots, slow queue polls, invalidated playback snapshots and a remote
detection racing a local selection.

The status API now includes the current `queueEnabled` setting.
Connected tablets apply it during their normal shared status polls, stop
or restart queue polling as appropriate, and close the queue modal when
disabled. Older queue responses cannot overwrite newer applied data or
restore a disabled queue. A confirmed local playback command invalidates
pending pre-command status snapshots; availability shares the existing
status request rather than starting a separate one.

The real PHP sandbox checks both independent API workers observe the
same queue setting before/after disabling and re-enabling queueing,
without issuing a playback command. The Stage 5.2 PHP concurrency cases
remain the authoritative tests of server locking. The simulated browser
server is not an FPP emulator or substitute for the real API tests.
Real FPP and physical two-tablet validation are separate from these automated tests.

## Stage 6.1 real-device release validation

The maintainer reported all 173 PHP and 61 JavaScript tests passing (234
automated tests) and all 22 real FPP validation checks passing on the Stage
5.3 development commit `cd41512`. This is the validation record, not an
assertion that every supported FPP version or future commit has been tested.

Repeat these checks on a test FPP installation with two tablets before
releasing substantial playback changes:

### Playback and filenames

- [ ] Sequence without spaces.
- [ ] Sequence containing spaces.
- [ ] Sequence containing special characters.
- [ ] Video selection.
- [ ] Background sequence resumes.
- [ ] Background playlist resumes.
- [ ] Playback with no configured background.

### Queue and scheduling

- [ ] FIFO progression.
- [ ] Progression inside an enabled schedule.
- [ ] Full queue and duplicate prevention.
- [ ] Disable queue during playback: waiting entries are cleared, current song continues.
- [ ] Re-enable queue: starts empty.
- [ ] Schedule closes during playback.
- [ ] Schedule reopens.

### Two-tablet synchronisation

- [ ] A song started on tablet one is shown on tablet two.
- [ ] Queue additions from both tablets.
- [ ] Only one next song starts on completion.
- [ ] Shared lockout with queue disabled.
- [ ] Tablet refresh during playback.
- [ ] Disconnect and reconnect a tablet.
- [ ] Administrator removal and clear reflected on both tablets.
- [ ] Queue enable/disable reflected without refreshing either tablet.

## Stage 6.2 continuous integration

The development-only workflow `.github/workflows/regression-tests.yml`
runs regression checks for pushes and pull requests targeting `main`,
pushes to `development/regression-tests`, and manual dispatch when the
workflow is available on the default branch. It lints the PHP sources,
runs PHPUnit on Linux (PHP 8.1 and 8.3) and Windows (PHP 8.3), and runs the
Node suite on Node 20 and 24. Each job has read-only repository permissions
and bounded execution time. No FPP installation, secrets, deployment,
production configuration, or real playback is part of CI.

Review the actual workflow results before merging; local automated and
physical-device results above are separate from hosted CI. The test suite
is not a substitute for testing differences in FPP versions, file formats,
filesystem behaviour and browser timing. In particular, queue progression
still relies on a connected touchscreen, and an accepted but unverified FPP
command could start later than the verification window.

### Hosted Windows lock isolation

The initial Windows CI run returned HTTP 503 for playback mutations before
the mock FPP server received any request. The sandbox now explicitly
redirects the production lock's temporary-directory lookup in the copied
API to its own temporary directory, avoiding dependence on a child PHP
process's `sys_temp_dir` resolution. Production `fopen` and `flock` code
remains unchanged.

`HarnessTest::testPlaybackLockIsSandboxedAndSharedBetweenWorkers` checks
that the actual lock file exists in the sandbox, that both worker processes
reject a mutation while the test process holds the same lock, and that
queue clearing works normally when it is released. CI runs this preflight
before the full PHP suite to report lock isolation failures directly.
