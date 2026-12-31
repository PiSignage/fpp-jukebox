# FPP Jukebox

FPP Jukebox is a Falcon Player (FPP) plugin that provides a touchscreen-friendly jukebox interface, allowing guests to select FPP sequences or configured video content while FPP continues to manage the main display.

The plugin is designed for interactive displays such as Christmas light shows, events, and other FPP installations where visitors can choose sequences without needing access to the FPP administration interface.

## Features

- Touchscreen guest interface
- Configurable Grid or List song layout
- Optional theme-aware Now Playing and queued song indicators with queue positions
- Individual FPP sequence selection
- Video content selection (configurable content type)
- Enable/disable individual sequences
- Custom sequence titles
- Custom sequence ordering
- Artwork support using the FPP media images directory
- Configurable jukebox title
- Optional QR code button and pop-up for donations or external links
- Configurable 12-hour or 24-hour touchscreen clock
- Inactivity handling, automatic song-grid scrolling, and an attract screen
- Preset themes and custom colours, with live preview and reset controls
- Semi-transparent panels that adapt to the selected theme
- Manual jukebox enable/disable control
- Optional scheduled availability with multiple time windows
- Server-managed selection lockout shared across connected tablets
- Multi-tablet Now Playing, queue and lockout synchronisation
- Live FPP playback status monitoring
- Automatic playback recovery after a touchscreen refresh
- Background Sequence, Playlist and Video support, or no configured background
- Immediate interruption of a background playlist for guest selections
- Automatic return to background playback
- Optional song queue with configurable limit
- Optional duplicate songs in the queue
- Compact queue button showing the queue count, with a modal for upcoming songs
- Admin queue management
- Automatic queue clearing when the jukebox becomes unavailable or queueing is disabled
- FIFO queue progression protected against concurrent tablet requests
- Advance insertion for eligible consecutive guest songs with a background playlist
- Support for filenames containing spaces and other special characters
- Per-sequence and daily play statistics
- Statistics dashboard with today, yesterday, last 7 days, last 30 days and lifetime totals
- Daily plays chart and most-played songs by period
- Statistics reset
- Live admin status page
- Handling of temporary FPP/API communication failures

## Requirements

- Falcon Player (FPP) 8 or later
- One or more FPP sequences
- A touchscreen, tablet, browser, or other device for the guest interface
- Artwork files are optional
- A modern browser for the theme preview and touchscreen display (including CSS `color-mix()` support)

## Installation

Install the plugin through the FPP Plugin Manager.

The plugin installation process creates the required plugin data directories and default configuration. Existing saved settings and statistics are retained on update. Jukebox settings are stored as a plain JSON object in `<configDirectory>/plugin.fpp-jukebox.json`. Updates convert the previous native key/value settings file automatically; back up the JSON file explicitly. Missing configuration fields inherit defaults; explicitly empty song and schedule lists remain empty.

Composer, PHPUnit and Node.js are development-only tools. They are not needed by the plugin on FPP.

After installation, open **Content Setup → Jukebox**. Use the **Jukebox Online** button on that page for optional Online configuration.

## Optional Jukebox Online

Share a public mobile song-selection page with visitors using [Jukebox Online](https://jukebox-online.fpp-zettle.co.uk). Pair using a single-use website code; local playback does not depend on the online service. See the [setup and troubleshooting guide](online/PRODUCTION.md). Online is off until paired and does not require opening inbound ports. See the [privacy and security details](#privacy-and-security).

## Guest Interface

The guest interface is provided by the plugin and communicates with the plugin API.

It is designed to run full-screen on a touchscreen or other browser-based kiosk device.

Guests can:

- View available songs/sequences
- View sequence artwork
- Select a sequence
- See the currently playing jukebox song
- See lockout information
- Open the upcoming songs modal using the queue count button when songs are waiting
- See when the queue is full
- See when the jukebox is unavailable
- See the on-screen clock (12-hour or 24-hour format)
- Open an optional QR code pop-up to scan a configured link
- Wake the interface from its inactivity attract screen by interacting with it

The interface continuously monitors FPP playback so it can react when a selected sequence starts and finishes. Multiple tablets connected to the same FPP instance share the current playback, queue and lockout state. A tablet can recover this information on refresh or after a temporary connection failure.

### Song Layout and Status Indicators

Choose a layout in the administration settings, then save and refresh the touchscreen:

- **Grid** (default): artwork tiles.
- **List**: single-column rows with artwork and titles.
- **Split**: Now Playing and the next three queued songs beside a scrolling song list. On an upright screen they sit above the list instead. Between guest songs, Now Playing shows the background show's current song if it is in the jukebox, and otherwise invites guests to pick one.

All layouts work with every theme. Split and Festive Lights also work on
Jukebox Online when connected to an updated website. Until the website
advertises support, the controller sends List and equivalent custom colours
without changing the local settings. Only a matching published catalogue
song is shared as background playback; it does not become a guest request
or change queue, lockout or request statistics.

The following options can be enabled independently:

- Highlight the currently playing guest song with a solid outline and Now Playing label.
- Highlight queued songs with a dashed outline and Queued label.
- Show queue positions on queued songs.
- Show Most Popular badge (enabled by default). Grid retains its existing badge; List displays a compact label below the title and playback or queue status. Disabling it does not affect play statistics.

Duplicate queue entries show their count and, when enabled, all queue positions. If a song is both playing and queued, its playing outline takes precedence and both labels are displayed. Normal background playback is not highlighted in the song list. Indicators use the shared playback and queue state across connected touchscreens.

## Touchscreen Inactivity Behaviour

The touchscreen includes inactivity features intended for unattended kiosks:

- After approximately **60 seconds** without interaction, the song selection grid can begin scrolling automatically.
- After approximately **120 seconds** without interaction, an attract screen is displayed.
- Touching or otherwise interacting with the attract screen returns guests to the selection screen.
- A short selection lock prevents the touch used to dismiss the attract screen from accidentally selecting a song.
- The QR code pop-up closes automatically after approximately **60 seconds** of inactivity.

These durations describe the current touchscreen behaviour; they are not documented here as administrator-configurable settings.

A brief (500 ms) song-selection lock is applied when the attract screen closes, preventing the dismissing touch from triggering a song beneath the overlay.

## Configuration

Sequences and other jukebox settings are configured from the plugin administration page.

### Content Type

The content type can be set to **Sequence** or **Video**. The touchscreen then presents the configured content for guest selection. Video files are managed through FPP; use the appropriate FPP media management tools rather than treating the jukebox as a video upload service.

### Song Entries

Each configured jukebox entry can have:

- FPP sequence
- Display title
- Artwork
- Enabled/disabled state
- Display order

Only enabled entries are available to guests.

Sequence files are provided by FPP and are not uploaded through the jukebox plugin. Filenames are preserved literally (including spaces, plus signs, percent signs and Unicode) and encoded as a URL path segment when making a playback request. Both immediate and queued playback use the same filename handling.

## QR Code Button

An optional QR code button can be enabled on the touchscreen. This can be used to direct guests to a donation page, charity website, or another external link.

The administrator can configure:

- Whether the button is enabled
- Button text
- Pop-up title
- Target URL encoded in the QR code
- Supporting message shown with the code

The pop-up includes a close control and closes automatically after a period of inactivity. A white QR code background is retained for readability and scanning reliability, regardless of the selected theme.

## Clock

The touchscreen can display a clock in its top-left corner. Choose the format in the administration settings:

- **24-hour** (default), such as `09:05` or `18:30`
- **12-hour**, such as `09:05 AM` or `06:30 PM`

The interface uses a single clock element that moves to the active jukebox screen. On the song selection screen, the clock scrolls away with the song list rather than covering song tiles. The clock is hidden while the QR code pop-up or inactivity attract screen is displayed.

## Themes and Appearance

The jukebox supports these built-in themes:

- **Default Dark**
- **Christmas**
- **Halloween**
- **Ocean Blue**
- **Purple**
- **Festive Lights**

Select a preset from the theme dropdown in the administration interface. Alternatively, select **Custom Colours** to configure:

| Setting | Purpose |
| --- | --- |
| Background | Main touchscreen background |
| Card Background | Song tiles and other card surfaces |
| Text | General interface text |
| Accent | Highlights, indicators, and accent controls |
| Accent Text | Text displayed on accent-coloured controls |
| Playing Border | Currently playing song outline |
| Queued Border | Queued song outline |

The **Theme Preview** updates immediately when a preset or custom colour changes. It shows a sample jukebox layout without changing the live touchscreen.

**Reset Custom Colours** restores the custom colour inputs to the Default Dark values and updates the preview. Neither preview changes nor resets affect the live jukebox until **Save Settings** is clicked.

**Festive Lights** also shows song progress as a string of coloured bulbs. It is designed with the Split layout in mind.

Panels such as Now Playing and the Queue button use semi-transparent backgrounds generated with CSS `color-mix()` from the card background colour. This keeps the panels coordinated with each theme without requiring a separate panel colour setting.

Themes are applied to the touchscreen when its configuration loads. Refresh the touchscreen after saving a different theme to see the updated appearance.

## Artwork

Artwork is stored in the existing FPP media images directory and should be uploaded using the normal FPP File Manager.

The plugin allows an image to be associated with each configured jukebox sequence.

## Jukebox Title

A custom title can be configured for the touchscreen interface.

For example:

`Jones Family Lights`

## Enable / Disable

The jukebox has a manual enabled setting.

When disabled:

- Guests cannot start new jukebox songs
- The touchscreen shows the unavailable state
- Waiting queue entries are not started

Normal FPP background playback remains under FPP control.

## Scheduled Availability

The jukebox can optionally be restricted to configured time windows.

Multiple schedule windows can be configured, for example:

- 17:00 - 19:00
- 20:00 - 22:00

When scheduling is enabled, the jukebox uses the FPP device’s local time. A valid window includes its start time and excludes its end time. Overnight windows such as `22:00`–`02:00` are supported. Equal valid start and end times mean all-day availability; scheduling enabled with no valid windows means the jukebox is closed. Invalid schedule entries are ignored.

If availability ends while a jukebox song is already playing, the current song is allowed to finish. Songs still waiting in the queue are discarded. A song already handed to FPP for after-current insertion may still play; FPP has no separate cancellation command for that insertion.

## Selection Lockout

A configurable lockout prevents repeated immediate selections from the touchscreen.

The lockout is reserved by the FPP plugin when a direct selection is started and released if playback fails. Its state is stored on the server, so refreshing or using another tablet does not bypass the lockout when queueing is disabled. Queue-enabled mode still allows guests to add waiting selections according to queue availability and duplicate settings.

If the selected song is still playing when the lockout expires, the selection interface becomes available again.

If the song finishes before the lockout expires, the lockout screen remains until the remaining lockout time has expired.

## Background Playback

FPP Jukebox supports three background playback modes:

- Sequence
- Playlist
- Video

A background item is optional. If none is selected, guest content can still be played and queued.

The background remains controlled by FPP. The jukebox interrupts it only when required for a guest selection.

The configured background is also used to distinguish normal background playback from an active jukebox selection.

### Background Sequence

When Background Type is set to `Sequence`, the configured FPP sequence is treated as the normal background playback.

Guest selections use the plugin's standard FPP sequence playback behaviour.

When jukebox playback finishes, normal FPP background behaviour can continue.

### Background Playlist

When Background Type is set to `Playlist`, select the FPP playlist that normally runs in the background.

Guest songs are started using FPP's `Insert Playlist Immediate` command.

This interrupts the running background playlist. When the inserted jukebox sequence finishes, FPP resumes the background playlist from the point at which it was interrupted.

```text
Background Playlist
        |
        v
Guest selects Song A
        |
        v
Song A interrupts Background
        |
        v
Song A finishes
        |
        v
Background Playlist resumes
```

If the queue is disabled and another song is selected while a jukebox song is already playing, the current jukebox song is stopped and the new selection is inserted immediately.

```text
Background Playlist
        |
        v
Song A
        |
        | New selection
        v
Song B
        |
        v
Background Playlist resumes
```

### Background Video

When Background Type is set to `Video`, select the media file FPP normally plays in the background. The plugin recognises that video as background playback, rather than a guest selection. Guest videos use `Insert Playlist Immediate`; direct guest sequence starts retain the normal FPP sequence start behaviour. Resumption depends on FPP's configured background playback.

## Queue

The jukebox queue is optional.

When the queue is disabled, guest selections are played immediately according to the configured background playback mode, subject to the shared lockout. If an after-current insertion was already submitted before queueing was disabled, new immediate requests wait for that handoff to be reconciled.

Disabling queueing in administration clears all waiting songs without stopping the current song. Re-enabling starts with an empty queue. Connected tablets update their queue display automatically. If a settings save is rejected because another playback request is in progress, try saving again once it completes.

When the queue is enabled:

1. If only the configured background is playing, the selected song starts immediately.
2. If a jukebox song is already playing, additional selections are added to the queue.
3. When the current jukebox song finishes, the next queued song starts automatically.
4. This continues until the queue is empty.
5. When no queued songs remain, normal FPP background playback continues.

Waiting songs retain FIFO priority even during a brief idle or background-playback gap. The server serialises playback and queue changes so simultaneous requests from multiple tablets cannot advance the same queue twice.

With a configured background playlist, the touchscreen's existing shared status poll requests advance insertion when an enabled guest selection has one to three seconds remaining. The server checks the queue, schedule and playback status again before using FPP's `Insert Playlist After Current` command. This is designed to avoid a brief return to background playback between queued songs.

Only the FIFO head is submitted to FPP at a time. A persistent shared journal prevents multiple tablets from overwriting the pending insertion. The queue entry and statistics are updated when FPP confirms the next selection is playing, not when the command is accepted.

Other background modes, consecutive identical filenames, missed timing windows and failed advance insertions retain ordinary queue progression. If a submitted insertion cannot be verified, the server waits for idle or background playback and a grace period before releasing it for fallback. The normal touchscreen monitors must remain active for queue progression and confirmation.

```text
Background Playlist
        |
        v
Song A
        |
        +---- Song B queued
        |
        +---- Song C queued
        |
        v
Song B
        |
        v
Song C
        |
        v
Background Playlist resumes
```

### Queue Button and Modal

When songs are waiting, the selection screen shows a compact **View Song Queue** button with the current queue count and configured limit. Tapping it opens a modal listing upcoming songs in queue order. Guests can close the modal using the Close button or by tapping outside it.

The button is hidden when there are no waiting songs. The queue list is read-only for guests; queue management remains available to administrators. The touchscreen continues refreshing the queue using its existing polling behaviour.

### Queue Limit

A maximum queue length can be configured.

When the queue reaches the configured limit:

- Additional songs cannot be added
- The touchscreen shows that the queue is full
- Song selection availability is updated accordingly

### Duplicate Queue Songs

Duplicate songs can optionally be allowed in the queue.

When duplicate queue entries are disabled, a song already waiting in the queue cannot be added again.

### Queue Administration

Administrators can:

- View queued songs
- View the current queue length
- Remove individual waiting queue entries
- Clear the queue

An already submitted insertion is marked **Committed** and cannot be removed individually from FPP. Clearing or disabling the queue removes waiting entries but preserves tracking of the committed insertion, which may still play. The administration interface displays a warning until the handoff is resolved.

## Playback Monitoring

The touchscreen monitors FPP playback status to detect:

- Background playback
- A jukebox song starting
- A jukebox song finishing
- Transition to the next queued song
- Return to background playback

The plugin uses FPP's playlist, sequence and media information to distinguish the configured background from jukebox playback. A successful FPP command alone is not proof of playback: the plugin checks that the requested content actually starts before recording the play.

Temporary FPP status failures are not treated as idle. Existing playback remains monitored, and the plugin will not advance a queue based only on an unavailable status. A failed queued start restores the waiting entry when possible; an item that repeatedly fails may need administrator removal. The touchscreen reconnects automatically after temporary communication failures.

## Page Refresh Recovery

If the touchscreen page is refreshed while a jukebox song is playing, the interface checks the current FPP state.

It can identify whether FPP is currently:

- Idle
- Playing the configured background
- Playing a configured jukebox sequence
- Playing another item

If a jukebox song is detected, the touchscreen restores the Now Playing state and continues monitoring playback.

Any active lockout is also restored.

## Play Statistics

Open **Jukebox Status** from the FPP Status menu, then select **View Statistics**. The live status page remains separate and links to the report.

- Select All time, Today, Yesterday, Last 7 days, Last 30 days or a custom date range.
- Review confirmed starts, unique songs, accepted requests, queue depth and wait times, busiest hour, daily and hourly charts, and popular songs.
- Filter recorded activity by event type or exact sequence filename. Load more retrieves older records.
- Export song totals or all matching activity as CSV, including request IDs where available.
- Refresh to retrieve current statistics. Reset permanently clears statistics and activity after confirmation.

A confirmed start means FPP verified playback began, not that the song finished. Accepted requests and starts can occur on different days. Cancelled events represent removed waiting entries, not stopped playback. Background playback is excluded. Older records may lack detailed activity or request IDs; the report uses the FPP PHP timezone.

Statistics require PHP PDO SQLite (check with `php -m` before updating). Existing `plugindata/fpp-jukebox/stats.json` is imported transactionally into `plugindata/fpp-jukebox/stats.sqlite` on first use and retained unchanged as a migration archive until statistics are reset. Subsequent writes use SQLite; settings, queue and pairing storage remain unchanged. Back up the database (including any SQLite journal/WAL files, with playback stopped) and the JSON archive before upgrading or resetting if history is important. A reset clears both active history and the archive and does not reimport it.

If upgrading directly from the earlier Enhanced Statistics development branch, the installer migrates its former `plugin.fpp-jukebox-stats.sqlite` database from the configuration directory. If GC2 storage has already been installed and an old development database still exists, the installer stops without choosing between potentially divergent histories. Keep both copies and reconcile or archive the older history explicitly before retrying. Do not delete either database to resolve a conflict unless the desired history has been backed up and confirmed.

## Admin Status

The plugin includes a live administration status page showing information such as:

- Jukebox availability
- Manual enabled state
- Schedule state
- Current FPP playback
- Background Sequence or Background Playlist state
- Jukebox playback
- Queue information
- Current/Now Playing information
- Link to the dedicated statistics report

The status page displays FPP playback and distinguishes configured background playback from guest jukebox playback.

## API

The plugin exposes API endpoints used by the administration and touchscreen interfaces.

The API base path is:

```text
/api/plugin/fpp-jukebox
```

### Sequences

```text
GET /sequences
GET /fpp-sequences
```

`/sequences` returns configured guest jukebox sequences.

`/fpp-sequences` returns sequences available from FPP.

### Playlists

```text
GET /fpp-playlists
```

Returns playlists available from FPP.

### Videos

```text
GET /fpp-videos
```

Returns videos available from FPP.

### Artwork

```text
GET /artwork
```

Returns available artwork.

### Status

```text
GET /status
```

Returns current jukebox availability and FPP playback status, including `enabled`, `scheduled`, `available`, `queueEnabled`, `playing`, `statusName`, `playlist`, `backgroundPlaying`, `contentFilename`, `currentFilename` (the file FPP is playing now, including inside a background playlist), playback timing, `lockoutSeconds`, `lockoutRemaining`, `advanceRequired` and `pendingInsertion`. The status endpoint is read-only. An unavailable FPP status returns HTTP 503 rather than a successful idle response.

### Play

```text
POST /play
```

Starts a selected jukebox sequence or adds it to the queue when appropriate.

### Configuration

```text
GET /config
```

Returns configuration required by the touchscreen interface.

### Queue

```text
GET /queue
POST /queue/next
POST /queue/advance
POST /queue/remove
POST /queue/clear
```

These endpoints retrieve the queue, start the next queued song, process or reconcile an eligible advance insertion, remove an item, and clear the queue. The advance endpoint returns `advanceState` (`ineligible`, `pending`, `started` or `fallback`). Ordinary queue progression cannot start another song while an insertion is pending. Busy playback mutations return HTTP 503 for retry. Admin removal accepts an integer `index` and optional `expectedSequence` to guard against removing a changed entry (HTTP 409). Automatic clearing uses `onlyIfUnavailable: true` to avoid clearing a queue after the jukebox has reopened.

### Statistics

```text
GET /statistics
GET /statistics/activity
POST /statistics/reset
```

Returns or resets jukebox play statistics, including daily history, period totals, and per-song period counts. Activity accepts optional inclusive calendar dates `from` and `to` (YYYY-MM-DD), `kind` (accepted, started, cancelled), exact `sequence`, and `before` (the previous response's nextBefore cursor). Each page contains up to 100 records.

## Frontend asset caching

CSS and JavaScript use independent SHA-256 content versions in the FPP
`plugin.php` asset URLs. On the next page load after an update, changed files
have new URLs and unchanged files can use their existing browser cache. The
touchscreen HTML is not stored, so a reload can discover the new versions.
No browser cache purge or plugin reinstall is needed just for an asset
change; an already open touchscreen still needs a reload.

## Privacy and security

Local use requires no account, analytics service or internet connection. The
guest interface and API are served by FPP, so protect FPP with its own password
and restrict access to your trusted display network. Do not expose FPP's
web server or API directly to the internet. The plugin does not add a network
listener or open firewall ports; it uses a private local Unix socket for
Online administration. Local API requests act on FPP playback, including
song selection, queue clearing and statistics reset.

- **Local records:** the queue keeps anonymous song selections until played or
  cleared. Statistics keep aggregate per-song and daily counts, not visitor
  identities or individual play timestamps. Reset Statistics on the Status page
  deletes the counts. The existing lifetime totals are retained on upgrades.
- **Optional Online:** explicitly pairing sends show title and public settings,
  song names, artwork, current playback, queue state, the most-popular song,
  pairing/authentication and acknowledgement data to
  `jukebox-online.fpp-zettle.co.uk` (or your configured test website and its
  advertised WebSocket host). It does not send a visitor's name or contact
  details, raw play history or hardware serial number. Do not put private
  information in public titles, artwork or QR links. The website has its
  own privacy and retention arrangements.
- **Request history:** the private request journal stores opaque request IDs,
  expiry and results to prevent duplicate playback. Expired records are
  removed after 24 hours past expiry while FPP is running, even if Online is
  disconnected. **Clear Expired Request History** in Online connection
  management removes older expired records immediately, without removing
  active reservations or records within the five-minute acknowledgement
  retry window.
- **Disconnect / Forget pairing:** Disconnect stops Online transfers; Forget
  Pairing removes local controller credentials. Revoke that controller on the
  website first. Both actions leave the local Jukebox available.
- **QR links:** the plugin encodes the configured link locally. A visitor
  chooses whether to open it on their phone. Pages served by this plugin do
  not load third-party CDN scripts or fonts.

All mutating API requests require `Content-Type: application/json` (including
POST requests with no body). Direct native clients on the trusted network
can continue to use the API; browser requests from a different origin are
rejected. Administration forms require same-origin browser context. This
prevents cross-site request forgery; it is not a replacement for FPP's own
authentication. Access FPP using its direct local origin rather than an
untrusted proxy or embedded external page.

## FPP Integration

The plugin uses FPP's local APIs to retrieve playback information and control sequences.

Important FPP APIs and commands used by the plugin include:

```text
/api/fppd/status
/api/sequence
/api/playlists
/api/playlist/{sequence}.fseq/start
/api/playlists/stop
```

For background playlists, guest songs are inserted using:

```text
/api/command/Insert%20Playlist%20Immediate/{sequence}.fseq
```

`Insert Playlist Immediate` is important because FPP suspends the background playlist, plays the inserted sequence, and then resumes the background playlist.

## Playback Behaviour Summary

### Queue Disabled + Background Playlist

```text
Background
   |
Song A selected
   |
Song A plays
   |
Lockout expires
   |
Song B selected
   |
Song A is stopped
   |
Song B plays
   |
Background resumes
```

### Queue Enabled + Background Playlist

```text
Background
   |
Song A selected and played
   |
Song B selected -> queued
Song C selected -> queued
   |
Song A finishes
   |
Song B plays
   |
Song C plays
   |
Background resumes
```

### Jukebox Becomes Unavailable

```text
Current jukebox song continues
        |
Waiting queue is discarded
        |
Current song finishes
        |
Background playback continues
```

## Troubleshooting

### First song is added to the queue instead of playing

Check that the configured Background Type and Background Sequence/Playlist match what FPP is currently playing.

The configured background is deliberately treated differently from a jukebox song. A selection should interrupt the background rather than being queued behind it.

### Background playlist does not resume

Confirm that Background Type is set to `Playlist` and that the correct FPP playlist is selected.

Background playlist playback relies on FPP's `Insert Playlist Immediate` behaviour.

### Queue button is not visible

The queue button appears only when there are songs waiting. It is normal for the button to be hidden when the queue is empty.

### Queue does not advance

Check the plugin status page and confirm that the current jukebox song has actually finished.

With a background playlist the next eligible item can be submitted during the final three seconds; otherwise ordinary progression starts the next queue item after playback ends. Check that queueing is enabled, the schedule is open, at least one touchscreen is monitoring playback, and FPP is responding. If a waiting item cannot be started, check the filename and remove that failed item from the queue if necessary.

### Touchscreen shows a playback error

Check that FPP is running and that the local FPP API is responding.

The touchscreen tolerates temporary status failures and continues checking playback. If the connection is lost, wait for it to recover. If FPP accepts a command but the requested content cannot be verified, check the actual filename and FPP playback status before trying again.

### Touchscreen still shows old CSS or JavaScript

The touchscreen page uses each CSS and JavaScript file's modification time (`filemtime()`) as a URL version parameter. Refresh the page after deploying a change. The new assets are requested when their file modification times change.

### Theme does not update on the touchscreen

Save the settings in the admin page, then refresh the touchscreen. Changes in the live admin preview alone are not applied to the guest interface.

### QR code is not displayed

Check that the QR code feature is enabled and that a target URL has been entered. If the button appears but the code cannot be scanned, check the URL and ensure the code is unobstructed.

### Video selection is not available

Confirm that **Video** is selected as the content type and that the intended video files are available to FPP.

### Artwork is missing

Confirm that the image exists in the FPP media images directory and that the correct artwork has been selected for the sequence.

## Notes

FPP remains responsible for the main show schedule and background playback.

The jukebox is designed to temporarily take control when a guest makes a selection and then return control to the normal FPP playback flow.

For background playlists, the plugin intentionally uses FPP's insertion behaviour rather than restarting the background playlist. This preserves the background playlist position when guest songs interrupt it.

## Development and testing

The regression suite runs independently of FPP, using temporary configuration and mock loopback HTTP servers for PHP and simulated touchscreen clients for JavaScript. See [tests/README.md](tests/README.md) for requirements, commands, coverage and real-device validation.

On a development computer:

```sh
composer install
composer run-script --timeout=0 test
npm test
```

On Windows PowerShell, use `npm.cmd test` if script execution is disabled. Do not run the test harness against a live FPP installation.

## License

GPLv2
