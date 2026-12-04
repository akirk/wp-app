# Package a WpApp Plugin

[Documentation index](README.md) · [Existing-plugin conversion](migrating-existing-apps.md)

A plugin's source tree and its installable distribution serve different purposes. WpApp needs Composer's autoloader at runtime, even when another active app supplies the selected framework provider.

## Source Branch

Keep application code and `composer.json` in source control. The convention used by Travel App and Cook App excludes generated dependencies and the app's lockfile:

```gitignore
/vendor/
composer.lock
```

Merge [the example ignore rules](examples/plugin.gitignore) with existing project rules. If dependencies are already tracked, stop tracking them while preserving local files:

```bash
git rm -r --cached vendor/
git rm --cached composer.lock
```

Run only the commands for paths that are currently tracked. Do not delete the local vendor directory while developing in an active plugin installation.

Configure a plugin-specific Composer autoloader suffix:

```json
{
    "config": {
        "autoloader-suffix": "myapp"
    }
}
```

Merge this setting into the existing Composer configuration. It complements wp-app's shared-provider handling; it does not select which plugin supplies the active framework.

## Distribution Branch or Release Tree

[The example GitHub Actions workflow](examples/build-dist.yml) builds `dist/main` from `main`. Production dependencies are installed with:

```bash
composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --no-plugins
```

The workflow force-adds ignored `vendor/` files only in its generated distribution commit. Its GitHub token needs write access to contents for that job. Branch protection must permit that job to update the generated branch. Install from the distribution branch or package its contents, not a ZIP of the source branch.

For a release workflow, build a separate tree from the source archive, install production dependencies there, and package that tree. Honor `.gitattributes` export exclusions, and keep source-only tests, CI files, and development dependencies out of the shipped plugin. Preserve each project's version-stamping and release checks.

Ignoring the lockfile means a later build may resolve a newer compatible framework version. If a project requires reproducible dependency versions, commit its lockfile and retain that policy. Both approaches keep `vendor/` out of the source branch and build it for distribution.

## Validate

Validate Composer, build the distribution in CI, and verify that the generated plugin contains `vendor/autoload.php`. Test activation on a disposable WordPress site with other wp-app consumers disabled; then test alongside another app to exercise shared-provider loading. Keep these tests separate from production data.
