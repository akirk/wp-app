# Shared runtime diagnostics and recovery

Every app uses one shared wp-app runtime in a request. **Tools > Site Health > Status** includes a WP Apps runtime check. Expand it and follow **Choose the shared runtime** to the existing **Settings > WP Apps** provider control. **Site Health > Info > WP Apps runtime** shows the loaded provider, version, filesystem path, selection reason, and alternatives for support reports. When an older bootstrap loads a newer runtime directly, diagnostics fall back to the loaded runtime and registered app metadata.

An administrator can choose **Automatic** or a specific active provider in WP Apps settings. This existing site-wide setting takes effect for all apps and visitors on the next request. The optional MU companion below adds an independent emergency provider form to Site Health; its saves require an administrator capability and a valid nonce and update only the provider field, preserving other stored options.

The loader excludes paused providers during WordPress Recovery Mode. It respects the filtered activation lists used by Health Check's troubleshooting mode, including network plugin filters. WordPress continues to handle fatal errors and recovery emails. An error in a consumer plugin can be caused by a runtime supplied by another plugin; compare the error's source file with Site Health's provider information.

## Configuration override

Before WordPress loads in `wp-config.php`, add:

```php
define( 'WP_APP_RUNTIME_PROVIDER', 'first' );
```

This restores the first-loaded copy and overrides the saved provider. Alternatively, pin a known working active provider:

```php
define( 'WP_APP_RUNTIME_PROVIDER', 'my-app/my-app.php' );
```

Missing, inactive, paused, or incomplete providers cannot be selected. The new bundled bootstrap falls back to automatic mode when a named override is unusable. Remove the constant when you want the saved provider setting to take effect again.

An older bootstrap running first does not understand these new constants or automatic newest-version selection. It keeps its previous loading policy. A supported older bootstrap may already honor the saved explicit provider setting; the independent MU companion below can enforce a pin before legacy loaders run.

## Optional independent MU companion

The standalone [tools/wp-app-recovery.php](../tools/wp-app-recovery.php) is available in this GitHub repository only. It is excluded from distribution archives and is never installed or updated by consumer plugins. It does not include code from a plugin's vendor directory to display its controls.

1. Download the file from a reviewed Git tag or commit using GitHub's **Raw** download. Save the PHP file, not the GitHub HTML page.
2. From the WordPress installation directory, install one copy:

   ```sh
   mkdir -p wp-content/mu-plugins
   cp /path/to/downloaded/wp-app-recovery.php wp-content/mu-plugins/wp-app-recovery.php
   ```

3. Open **Tools > Site Health > WP Apps**. The companion adds this emergency tab independently of the bundled library, even when an older copy supplies the runtime.

During WordPress Recovery Mode, the companion skips regular plugins on Site Health requests and the provider-save handler. This keeps those controls independent of a broken runtime. Other requests and the saved plugin activation lists are unaffected. WordPress still enforces the normal login, capability, and nonce checks.

If the runtime fails before you can open Site Health, use WordPress's Recovery Mode link. If that is unavailable, temporarily add this to `wp-config.php` with the companion installed:

```php
define( 'WP_APP_RUNTIME_RECOVERY', true );
```

Then open `/wp-admin/site-health.php`. This explicitly isolates Site Health and its provider-save request; it does not bypass authentication. With an existing administrator login, you can select a working provider and restore the site for visitors. If the login page also fails, use the `WP_APP_RUNTIME_PROVIDER` override, hosting tools, or WP-CLI with `--skip-plugins` to regain access. Remove temporary recovery constants afterward.

The companion honors an explicit provider or `first` configuration override before ordinary and network plugin bootstraps. This supports a manual recovery pin even when an older bootstrap would otherwise win. Automatic newest-version selection remains the bundled bootstrap's responsibility. The provider must have a supported Composer file manifest and bootstrap. Other MU plugins, drop-ins, and theme failures remain outside the companion's recovery scope; WP-CLI retains its own plugin-loading controls.

To update the companion, download a reviewed replacement separately and replace only `wp-content/mu-plugins/wp-app-recovery.php`. To remove it, delete that file and temporary recovery constants. The saved site-wide provider choice remains in effect through supported bundled loaders. No files are generated and no framework class is required by the companion's Site Health controls.

See [Release compatibility and upgrade CI](release-compatibility.md) for the actual historical-package matrix and its expected load-order behavior.
