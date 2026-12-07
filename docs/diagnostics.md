# Inspect App Setup

[Documentation index](README.md)

App configuration can become incomplete after conversion, route changes, or plugin updates. These checks inspect configuration without changing it.

## Select the Site

First determine whether WordPress is multisite:

```bash
wp core is-installed --network
```

The command is silent; exit status `0` confirms multisite. On an installed single-site WordPress, it exits nonzero.

On a single-site installation, omit `--url`. On multisite, list the sites and select the intended one:

```bash
wp site list --fields=blog_id,url
wp --url=https://example.org/site/ app doctor --app=my-app --inspect-setup
```

Use that site's `--url` with the commands below. The working plugin directory does not select a network site; selecting the wrong site can make `app` appear unregistered.

## Inspect Configuration

```bash
wp app doctor --app=my-app --inspect-setup
wp app doctor --app=my-app --inspect-setup --format=json
```

Omit `--app` to inspect all registered app paths, including display metadata without a router. The report checks the router, readable home template, effective app-level capability, My Apps entry, effective icon setting, and stored app/PWA endpoint rewrite rules. `info` rows describe settings; `warning` and `error` rows identify things to review. A deliberately disabled launcher is informational.

The report does not render templates, make HTTP requests, change options, or flush rewrites. Route-specific capabilities and REST permission callbacks still need review. Check rendered navigation and the favicon in a browser. Missing app icons fall back to a letter badge or the WordPress site favicon; WP Apps settings can override a configured icon.

Run the existing asset-leak and duplicate-id report separately:

```bash
wp app doctor --app=my-app
```

Global-hook advisories are grouped by app, hook, and source file. Bundled framework callbacks are excluded, and `--app` limits these advisories to the selected app. Different hooks and source files remain separate findings.

Use [create-wp-app's conversion guide](https://github.com/akirk/create-wp-app/blob/main/docs/migrating-existing-apps.md) for the development workflow, including replacing custom routing, preserving saved state, scoping CSS, offline browser verification, and building a distribution. Setup diagnostics are general runtime health checks, not an automatic migration command.

Runtime Composer archives omit these guides. The full original documentation is at [github.com/akirk/wp-app](https://github.com/akirk/wp-app/blob/main/docs/README.md); consult the matching release tag if the installed version differs from `main`.
