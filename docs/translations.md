# Framework translations in bundled installations

wp-app uses the literal `wp-app` text domain for framework-specific strings.
Shared WordPress labels such as “Log In” deliberately use the `default` domain
and reuse core's existing translations. Consumer app strings keep their app's
own domain.

The framework registers its package's `languages/` directory on WordPress
`init`, at priority 0. If loaded after `init`, it registers the directory
immediately. The selected framework provider's package supplies the catalog,
just as it supplies the framework classes and assets. Do not rewrite domains
for each consumer: several apps can share one loaded framework.

`languages/wp-app.pot` is the translation template. Compile translations to
`languages/wp-app-<locale>.mo` (for example `wp-app-de_DE.mo`) and include them
in the Composer distribution. The template is not a translated catalog: until
a locale has a supplied catalog, framework-specific strings remain in English.
WordPress.org does not automatically provide these catalogs through the
consuming plugin's language packs.

Regenerate the template with:

```sh
wp i18n make-pot . languages/wp-app.pot --domain=wp-app --exclude=vendor,tests --skip-js
```

Run `composer phpcs:library` to check translations and security independently
of the consuming plugin's slug. A consumer's Plugin Check can still flag the
library's `wp_app_` prefix or its `wp-app` text domain as different from that
plugin's identity. Plugin Check’s PHP review rules exclude conventional `vendor/` directories;
a custom Composer directory can expose these identity checks. Those findings
require library-aware review; changing the
framework identity to each consumer's slug would break shared loading. The
separate library checks do not replace checking the consumer's built package.
