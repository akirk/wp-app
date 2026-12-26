# Shared runtime diagnostics and recovery

Every app uses the same wp-app runtime in a request. A new provider can expose an incompatibility in another plugin. The plugin containing a fatal error is not necessarily the plugin that supplied the runtime.

## Site Health and session trials

With a current bundled copy loaded, **Tools > Site Health > Info > WP Apps runtime** shows the loaded provider, runtime version and path, selection reason, requested override, and discovered alternatives. Paused providers are excluded during WordPress Recovery Mode. Providers disabled by Health Check's troubleshooting filters are not rediscovered; the same rule applies to network plugin filters.

**Tools > WP Apps runtime recovery** lets an administrator try a provider for their current WordPress login session. Choosing **First-loaded copy** bypasses automatic upgrades and the saved provider selection. Choosing **Use saved site policy (end trial)** restores the site's normal selection. The dashboard link tests the runtime outside the isolated recovery screen.

Trials require an administrator capability and a valid nonce. They are bound to the exact authenticated login cookie and its WordPress session token, expire after one hour, and stop applying when that login session is revoked or the user loses their stored administrator capabilities. Early validation uses stored roles (or multisite super-admin membership); administrator access granted only by a late plugin capability filter does not qualify for early trials. They do not update the global provider option or affect other browsers or visitors. Active trial responses send no-cache headers and set `DONOTCACHEPAGE` for cooperating page caches. The administrator's browser receives an HttpOnly, SameSite cookie; the recovery grant is stored in a site-local transient. Do not copy these cookies into support reports. A newly issued trial does not extend an existing grant's one-hour expiry.

If a fatal occurs, recovery records the error message and actual source file alongside the selected provider and version for that administrator, for one hour. WordPress's fatal-error screen and Recovery Mode keep their normal behavior. When the runtime itself cannot load, use the optional independent companion below.

## Configuration escape hatch

Before WordPress loads in `wp-config.php`, add:

```php
define( 'WP_APP_RUNTIME_PROVIDER', 'first' );
```

This overrides both session trials and the saved site provider and restores the first-loaded copy. Alternatively, pin a known working active provider:

```php
define( 'WP_APP_RUNTIME_PROVIDER', 'my-app/my-app.php' );
```

A missing, paused, inactive, or incomplete provider cannot be pinned; selection falls back to the automatic policy. Remove the constant when you want normal settings or session trials to take effect again. This constant requires the new bootstrap or the MU companion; an older bootstrap running first will not read it.

## Optional independent MU companion

The standalone [tools/wp-app-recovery.php](../tools/wp-app-recovery.php) is available in this GitHub repository only. It is excluded from Composer distribution archives and is never installed or updated by consumer plugins. It contains its own copy of the early loader and recovery controls, with no includes from any plugin's vendor directory.

1. Download the file from a reviewed Git tag or commit using GitHub's **Raw** download. Save the PHP file, not the GitHub HTML page.
2. From the WordPress installation directory, install one copy for the site:

   ```sh
   mkdir -p wp-content/mu-plugins
   cp /path/to/downloaded/wp-app-recovery.php wp-content/mu-plugins/wp-app-recovery.php
   ```

3. Visit the dashboard as an administrator while it is working. This arms an hour-long recovery grant for that login session.
4. Open `/wp-admin/tools.php?page=wp-app-runtime` to manage trials. With a valid administrator grant, the companion skips bundled app plugins on this screen and its form handler so their broken runtime cannot block the controls. Other requests still load the apps. The same exclusions apply to network plugins, without changing their saved activation state.

The companion also chooses and loads the shared runtime when WordPress reads its filtered active-plugin lists, before ordinary or network plugins' Composer loaders. On single sites this happens after WordPress initializes Recovery Mode. This allows automatic selection, configuration overrides, and session trials to work even when an older bundled bootstrap would otherwise win. A legacy package must still have a supported Composer file manifest and bootstrap. Other MU plugins, drop-ins, and theme failures remain outside the companion's recovery scope. WP-CLI retains its own plugin-loading controls; the companion does not eagerly load a runtime in CLI requests.

### If the site is already broken

A fresh installation of the companion cannot assume it has previously authenticated an administrator. If you have no valid recovery grant, temporarily add this to `wp-config.php`:

```php
define( 'WP_APP_RUNTIME_RECOVERY', true );
```

With the companion installed, this makes its recovery screen and form handler skip bundled app plugins even before a recovery grant has been issued. WordPress still requires its usual login, administrator capability, and form nonce. It does not bypass login or grant permission to change settings. If a normal login/dashboard request still fails, use WordPress Recovery Mode, or temporarily pin a working provider using `WP_APP_RUNTIME_PROVIDER`. The recovery screen itself can also be opened directly with an existing valid login cookie. Remove `WP_APP_RUNTIME_RECOVERY` after regaining access.

The normal bundled library cannot guarantee a working recovery screen after an early fatal. Without the MU companion, use WordPress Recovery Mode, a working provider/configuration override, or temporarily deactivate the affected plugins through your hosting tools or WP-CLI with `--skip-plugins`.

### Updating or removing the companion

Consumer plugin updates do not update this file. Download a reviewed replacement separately and replace only `wp-content/mu-plugins/wp-app-recovery.php`. To remove the companion, delete that file and any temporary recovery constants. An existing session trial can still apply through a current bundled loader until it is ended or expires. Ordinary bundled loading then resumes, including the first-bootstrap limitation.

For maintainers, regenerate the standalone file with `php tools/build-recovery.php` after changing `src/class-runtime.php`. CI checks that the committed companion matches its source and exercises it against real Composer installations, WordPress login sessions, and a deliberately fatal consumer plugin.
