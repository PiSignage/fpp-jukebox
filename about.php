<div class="container-fluid">

    <h2 class="mb-4">
        Jukebox
    </h2>


    <div class="card">

        <div class="card-body">

            <h5>
                About Jukebox
            </h5>

            <p>
                Jukebox allows guests to select individual
                FPP sequences from a touchscreen interface.
            </p>

            <p>
                The administrator can choose which sequences
                are available to guests and arrange their
                display order.
            </p>

            <p>Optional Jukebox Online is disabled until you pair. It sends show settings, song names, artwork and playback information to the paired website so visitors can request songs. You can disconnect Online without disabling the local interface.</p>
            <p><a href="plugin.php?plugin=fpp-jukebox&amp;page=content.php">Jukebox settings and Online management</a></p>
            <p>Full docs found here: <a href="https://fpp-zettle.co.uk/docs/Jukebox">Docs</a></p>

            <h5 class="mt-4">
                Guest Interface
            </h5>

            <p>
                The guest touchscreen interface is available
                from:
            </p>

            <pre>plugin.php?plugin=fpp-jukebox&page=www/index.php&nopage=1</pre>

            <p class="text-muted">
                The above url will display jukebox interface. Just add your FPP ip address.
            </p>

            <h5 class="mt-4">Jukebox Statistics</h5>
            <p>Open <a href="plugin.php?plugin=fpp-jukebox&amp;page=statistics.php">Jukebox Statistics</a> via Jukebox Status to view guest requests, confirmed starts, popular songs, hourly and daily charts, queue depth and waiting times.</p>
            <p>Select a reporting period or custom dates. Filter activity by event type or exact sequence filename, load older records, or export all matching activity as CSV. Refresh retrieves current data.</p>
            <p>Request IDs link accepted, started and cancelled events. A start does not prove completion. Cancellation means a waiting entry was removed; background playback is excluded. Older history may lack request IDs or detailed metrics. Dates use the FPP PHP timezone.</p>
            <p>Statistics are stored locally in SQLite (PHP PDO SQLite required). Existing JSON statistics are imported automatically. Reset permanently clears statistics and activity after confirmation; export or back up important history first.</p>

        </div>

    </div>

</div>
