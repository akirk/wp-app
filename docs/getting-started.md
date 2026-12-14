# Getting Started

[Documentation index](README.md)

Build modern web applications on WordPress with routing, admin bar integration, and theme isolation.

## Why WordPress for Web Applications?

WordPress isn't just for blogs. It's a powerful foundation for web applications:

- **Built-in User Management** - Complete authentication with roles and permissions
- **Universal Hosting** - Deploy anywhere WordPress runs
- **Security & Updates** - Automatic security updates and proven practices
- **Rich Ecosystem** - 60,000+ plugins for payments, email, analytics, and more
- **Admin Interface** - Professional backend without building from scratch
- **Global Ready** - Built-in i18n, multisite, and SEO optimization

**WpApp** makes it easy to build clean applications on WordPress while leveraging all these benefits.

## Try it Now

Try the examples instantly in your browser with WordPress Playground:

- [Minimal App](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/akirk/wp-app-examples/main/minimal-app.json) - The simplest possible WpApp
- [Community App](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/akirk/wp-app-examples/main/community-app.json) - Full-featured example with database, REST API, and admin integration

## Installation

For an existing plugin, follow [the create-wp-app conversion guide](https://github.com/akirk/create-wp-app/blob/main/docs/migrating-existing-apps.md) instead of replacing its working entry point or application structure. See [Packaging](https://github.com/akirk/create-wp-app/blob/main/docs/packaging.md) before distributing a source ZIP.

```bash
composer require akirk/wp-app
```

## Quick Start (Minimal Example)

The simplest possible WpApp requires just 3 lines:

```php
<?php
/**
 * Plugin Name: Minimal App
 */

require_once __DIR__ . '/vendor/autoload.php';
use WpApp\WpApp;

$app = new WpApp( __DIR__ . '/templates', 'minimal' );
$app->init();
```

Create `templates/index.php`:

```php
<!DOCTYPE html>
<html <?php wp_app_language_attributes(); ?>>
<head>
	<title><?php wp_app_the_title( 'My App' ); ?></title>
	<?php wp_app_head(); ?>
</head>
<body>
	<?php wp_app_body_open(); ?>
	<h1>Welcome to My App!</h1>
	<?php wp_app_body_close(); ?>
</body>
</html>
```

Your app is now available at `/minimal`!

## Template Functions

See [Templates](templates.md) for the page skeleton and helper reference, [Assets](assets.md) for CSS and JavaScript, and [Rendering Gutenberg Content](gutenberg-content.md) for block content.

## Testing with WordPress Playground

You can run your plugin locally without a full WordPress installation using the Playground CLI:

```bash
npx @wp-playground/cli@latest server --auto-mount --login
```

Run this from your plugin directory. It will start a local WordPress instance with your plugin automatically mounted and activated.

## Requirements

- PHP 7.4 or higher
- WordPress 5.0 or higher

## Next Steps

- [Configuration](configuration.md) - All configuration options
- [Routing](routing.md) - URL patterns and parameters
- [Masterbar](masterbar.md) - Admin bar customization
- [Access Control](access-control.md) - Authentication and permissions
- [BaseApp Pattern](baseapp.md) - Structured architecture for larger apps
- [Offline PWA Support](offline-pwa.md) - Installable apps and offline caching
- [Client-Side Encryption](encryption.md) - Encrypted-field app pattern
- [Abilities](abilities.md) - Exposing your app to assistants and other apps
