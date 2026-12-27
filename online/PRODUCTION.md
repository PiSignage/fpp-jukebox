# Production setup (development preview)

The production origin is https://jukebox-online.fpp-zettle.co.uk. On a fresh test FPP, run sudo bash online/setup-production.sh from the plugin directory. This explicit opt-in installs Python dependencies as fpp and provisions the fixed HTTPS origin. Existing manager settings are not overwritten. The separate administrator key remains required pending verification of FPP administrator authentication and CSRF protection. Pairing automatically enables the controller in this production setup. Existing development provisioning retains its original behaviour.

Do not run on the live display. Existing development installations need a deliberate migration, not an overwrite. Verify local playback, installation, upgrade, disable, reboot, revoke and removal before release.
