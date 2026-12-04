# Convert an Existing Plugin to WpApp

[Documentation index](README.md)

Keep the application's behavior and data while replacing its WordPress page wrapper. A direct `WpApp` instance is sufficient for a small existing app; introducing `BaseApp` or changing storage is optional.

## 1. Record the Existing Contract

Before editing, record the app URL, routes, public/private access, script and style URLs, launcher name and icon, and any custom WordPress rewrite rules. Also record localStorage keys, IndexedDB databases, service worker URL and scope, and how the app confirms that a download is ready offline.

Keep the app URL and browser storage keys unless the conversion explicitly includes a data migration. Test a saved item or in-progress game before and after the change. Browser Back/Forward behavior remains the app's responsibility; WpApp routes do not implement history for views inside a single page.

## 2. Install and Initialize WpApp

From the existing plugin directory:

```bash
composer require 'akirk/wp-app:^2.4'
```

Keep the existing plugin header and add the framework to the plugin's entry point. This example preserves an existing **public** app at `/my-app/`:

```php
use WpApp\WpApp;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

$my_app = new WpApp( __DIR__ . '/templates', 'my-app', [
    'app_name'      => 'My App',
    'app_icon'      => plugins_url( 'assets/icon.svg', __FILE__ ),
    'require_login' => false,
] );
$my_app->init();

register_activation_hook( __FILE__, function () use ( $my_app ) {
    $my_app->router()->flush_rules();
} );
```

WpApp is private by default. For a private app, explicitly configure `require_login => true` or its required capability. A configured `require_capability` takes precedence over `require_login`. Front-end access settings do not automatically protect arbitrary existing REST endpoints: review their permission callbacks separately. See [Access Control](access-control.md).

`init()` registers the home route (`templates/index.php`) and launcher integration. Register additional routes with `$my_app->route( 'details/{id}' )`, supplying a template and parameters when needed. See [Routing](routing.md).

Remove the old app-only rewrite rules, query-var registration, `template_redirect` rendering callback, and manual `exit` used to render the page. Preserve unrelated plugin routes and hooks. Do not have both routers claim the same URL.

After an existing active plugin is converted, run a one-time rewrite refresh for the correct site:

```bash
wp --url=https://example.org rewrite flush
```

The activation hook covers future activations; it does not rerun merely because source files changed. Avoid flushing on every request.

## 3. Move the Page Wrapper Into a Template

Use `templates/index.php` for the home page. Keep existing application markup in a partial if that reduces the change:

```php
<?php
$plugin_file = dirname( __DIR__ ) . '/my-app.php';
wp_app_enqueue_style( 'my-app', plugins_url( 'assets/app.css', $plugin_file ), [], filemtime( dirname( __DIR__ ) . '/assets/app.css' ), 'my-app' );
wp_app_enqueue_script( 'my-app', plugins_url( 'assets/app.js', $plugin_file ), [], filemtime( dirname( __DIR__ ) . '/assets/app.js' ), [ 'strategy' => 'defer', 'in_footer' => true ], 'my-app' );
?>
<!DOCTYPE html>
<html <?php wp_app_language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php wp_app_the_title( 'My App' ); ?></title>
    <?php wp_app_head(); ?>
</head>
<body class="my-app-page">
    <?php wp_app_body_open(); ?>
    <main class="my-app">
        <?php require dirname( __DIR__ ) . '/app-content.php'; ?>
    </main>
    <?php wp_app_body_close(); ?>
</body>
</html>
```

Replace `wp_head()` and `wp_footer()` with the app helpers. The body-open helper supplies shared navigation; the head helper supplies the app favicon and scoped assets. Keep static CSS and JavaScript in external files and pass the app scope explicitly to the asset helpers. See [Templates](templates.md) and [Assets](assets.md).

## 4. Use One App Identity

The constructor's `app_name`, `app_icon`, and `launcher` options supply navigation and launcher metadata. After `init()`, My Apps registration is automatic; remove the app's old `my_apps_plugins` filter. My Apps itself remains optional. `launcher => false` deliberately disables launcher integration.

Registering metadata directly with `Registry::register_app_metadata()` only supplies display metadata. It does **not** create routes, initialize a WpApp instance, or register the My Apps filter. It is not a substitute for constructing and initializing the app.

Image icons and Dashicons can also supply the favicon through `wp_app_head()`. Settings > WP Apps can override the default icon or name, so verify their effective appearance in the browser. See [Configuration](configuration.md#launcher-integration).

## 5. Scope the Existing CSS

An app shares its page with the WordPress admin bar or framework navigation. A reset such as `* { margin: 0; padding: 0; }`, global button/input styling, or body padding can affect that navigation.

Scope application resets and control styles to the app wrapper, and apply horizontal content padding to that wrapper instead of the body:

```css
.my-app, .my-app *, .my-app *::before, .my-app *::after {
    box-sizing: border-box;
}
.my-app { padding: 0 1rem; }
.my-app button, .my-app input { font: inherit; }
```

Check desktop and mobile layouts, navigation menus, focus outlines, and horizontal overflow. A diagnostic can report registrations but cannot establish that the rendered layout is correct.

## 6. Choose Offline Ownership Explicitly

Converting the page to WpApp does not automatically replace an existing service worker. Either retain the existing offline implementation deliberately or migrate it as a separate, testable step.

For framework-managed offline support, configure `pwa` on the WpApp instance. Select the app scope, required assets, cache version, allowed asset paths, and offline fallback. Dynamic downloads can use `window.wpAppPwa.cacheUrls(urls, requiredUrls)`; its promise means that the request was sent, **not** that all files finished downloading. Listen for the configured cache-status event and confirm both `ok` and that every required URL is present in `cachedUrls` before displaying “ready offline.” Other cache operations may emit events too. See [Offline PWA](offline-pwa.md) and [App shells and local data](offline.md).

Remove the old registration code and custom worker only when the replacement has been tested. Browsers retain registrations across deployments: plan the change of worker URL and scope. On a single-user development installation, manually unregistering that app's old worker may be sufficient. Do not unregister workers belonging to other apps, or clear saved application data as part of this step.

### Offline Browser Verification

1. Start with a fresh browser profile to test installation without an existing worker.
2. Load the app online and wait for confirmation that all required assets and chosen data are cached.
3. Create or open a saved item, draft, or puzzle and record its state.
4. Disable the network, reload the page, and open the saved item. Confirm the page, scripts, styles, icons, and required downloaded data still work, with no HTML responses masquerading as JavaScript or JSON.
5. Re-enable the network and verify updates, pending work, and existing progress. Separately test an existing browser profile to validate the registration upgrade path.

“Service worker registered” and “files requested” do not prove an app works offline. Verify servers with `Vary: Accept` headers too: URL-cached responses and browser requests can carry different headers.

## 7. Build Dependencies for Distribution

Follow the source/distribution separation used by [Travel App](https://github.com/akirk/travel-app) and [Cook App](https://github.com/akirk/cook-app):

- Commit `composer.json` and source files.
- Ignore `vendor/` and `composer.lock` in the app source branch; retain the local installation for development. Merge [these ignore rules](examples/plugin.gitignore) into the app's existing `.gitignore`.
- Install production dependencies when building an installable distribution. A source ZIP without `vendor/autoload.php` is not installable by itself.

Copy [the distribution workflow](examples/build-dist.yml) into the app's `.github/workflows/build-dist.yml`, adapting its source branch if necessary. It runs Composer without development dependencies, plugins, or scripts, then bundles `vendor/` on `dist/main`. The distribution branch is regenerated from source; it is not a place for manual edits. Existing release/deployment workflows should install dependencies in their build tree too. Preserve existing project-specific checks and release metadata.

Apps that intentionally require a committed lockfile for reproducible builds can keep that policy; the framework does not require either policy. An `autoloader-suffix` unique to the plugin avoids generated Composer class-name collisions between apps. See the [packaging reference](packaging.md).

## Verify the Conversion

Run the read-only migration report for the correct site and app path:

```bash
wp --url=https://example.org app doctor --app=my-app --migration
wp --url=https://example.org app doctor --app=my-app --migration --format=json
wp --url=https://example.org app doctor --app=my-app
```

The migration report checks the router, home template, app-level access, launcher entry, configured icon, and saved app/PWA rewrite rules. `info` rows explain effective settings; `warning` and `error` rows point to things to review. It does not change options, flush rules, render templates, or make HTTP requests. The existing report without `--migration` checks cross-app asset leaks and duplicate ids.

Finally load the app as the intended users, including signed out for public apps. Check its effective favicon, shared navigation, saved state, browser Back/Forward, and offline behavior. If a changed page still references old asset versions, inspect and clear only that app's stale server/page cache before drawing conclusions about the migration.
