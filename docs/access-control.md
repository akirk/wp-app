# Access Control

[Documentation index](README.md)

WpApp uses WordPress capabilities to control access to your app and individual routes. If the app registers post types or taxonomies, declare them with the `post_types` / `taxonomies` options so their REST reads are gated too — see [REST API Access Control](#rest-api-access-control).

## App-Wide Access Control

### Per-user permissions

Under **Settings → WP Apps → Permissions**, select an app to see who can open it. Choose **Allow**, **Deny**, or **Default** next to a member and select **Save**. Select a member’s avatar or name to review a member’s saved access, launcher visibility, and desktop pins. On the **Apps** tab, expand an app to preview access for up to four site members. Select **Manage permissions** to see its full list. Default restores the app’s normal capability check. You need permission to manage settings, list and edit users, and edit the selected account.

Rules apply to the signed-in user on this site. Deny hides the app from navigation and blocks its routes and declared REST reads. Allow grants app access and REST reads that inherit the app’s rule. Explicit route, shell and per-type capabilities still apply. WordPress roles and capabilities stay unchanged.

Public apps remain accessible when signed out. Custom endpoints must enforce their own permissions. Use `\WpApp\Registry::can_user_access_app( 'my-app' )` alongside any action-specific checks.

### Require Login

Apps require a logged-in user by default. To make an app public, set `require_login => false`:

```php
// Explicit (also the default)
$app = new WpApp( __DIR__ . '/templates', 'my-app', [
	'require_login' => true,
] );

// Public app - opt out of the default
$public_app = new WpApp( __DIR__ . '/templates', 'my-app', [
	'require_login' => false,
] );
```

### Optional login introduction

Set `'app_url' => 'https://example.org/about/'` to link to a public page about
your app from the WordPress login screen. The router adds `wp_app` to the
login URL and preserves the original destination in `redirect_to`. Use
`$app->get_router()->get_login_url()` for a manual sign-in link.

The introduction uses the app name, optional icon and the plugin description
when available. It stays hidden for regular logins and under the anonymous
404 policy. The identifier only selects presentation and grants no access.

### Optional app landing page

Choose **Show page with app snippet** under **Settings → WP Apps → General → Logged-out
behavior** to show signed-out visitors a page in the active WordPress theme.
For apps with an `app_url`, it includes the same introduction as the login snippet: app icon, “Curious about [app name]?”,
plugin description when available, “You can have your own, too.” and an
“Explore [app name] →” link to `app_url`. A separate login link preserves the
requested app destination.
When `app_url` is omitted, the owning plugin’s Plugin URI is used instead.
Apps without either website URL continue to redirect to login. This is the default when no login behavior has been chosen and the login URL is unmodified.
Previously saved login choices are preserved.

### Require Specific Capability

Restrict to users with specific capabilities:

```php
// Editors and above
$app->require_capability( 'edit_others_posts' );

// Administrators only
$app->require_capability( 'manage_options' );

// Custom capability
$app->require_capability( 'access_my_app' );
```

### Logged-out behavior

Under **Settings → WP Apps → General → Logged-out behavior**, choose how private apps
respond to signed-out visitors.

- **Show page with app snippet** shows the themed landing page for apps with an `app_url`.
- **Redirect to login (show app snippet)** shows the introduction for apps with an `app_url`.
- **Redirect to login (hide app snippet)** also hides introductions on previously shared login links.
- **Return 404** keeps the login URL hidden and sends a non-cacheable 404 without a login link.

Until a choice is saved, sites using the previous automatic setting and new
sites default to Return 404 when the login URL is modified, ignoring HTTPS-only
changes. Otherwise they show the explanatory page for apps with an `app_url`,
unless a previous login behavior was explicitly saved. Saving the settings makes the displayed choice explicit.

With Return 404, visitors must sign in before opening the app, including after
session expiry. The check runs before canonical redirects and covers query-string
URLs and nonexistent routes. Public routes, signed-in permissions, REST access,
and public media URLs are unchanged.

### How `require_login` and `require_capability` work together

`require_login` is the simple switch: does a visitor need to be logged in at all?
`require_capability` is the precise one: which WordPress capability must the user
have? They resolve to a single requirement:

| `require_login` | `require_capability` | Result |
|-----------------|----------------------|--------|
| `true` (default) | not set | logged-in user (`read`) |
| `false` | not set | public, no login |
| any | `'manage_options'` | `manage_options` |

A capability always wins. Checking a capability only makes sense for a logged-in
user, so `require_capability` implies `require_login => true`; setting
`require_login => false` alongside a capability has no effect. The reverse also
holds: `require_login => true` never lowers an explicit capability to `read`.

`require_login => true` is therefore just shorthand for `require_capability =>
'read'` — every WordPress user, including subscribers, has `read`.

## Common WordPress Capabilities

| Capability | Who Has It |
|------------|-----------|
| `read` | All logged-in users |
| `edit_posts` | Contributors and above |
| `publish_posts` | Authors and above |
| `edit_others_posts` | Editors and above |
| `manage_options` | Administrators only |

See [WordPress Roles and Capabilities](https://wordpress.org/documentation/article/roles-and-capabilities/) for a complete list.

## Per-Route Access Control

Different routes can have different access requirements:

```php
// Public routes (no restriction)
$app->route( '' );
$app->route( 'about' );

// Logged-in users only
$app->route( 'dashboard', 'dashboard.php', [], 'read' );
$app->route( 'profile', 'profile.php', [], 'read' );

// Content creators
$app->route( 'create', 'create.php', [], 'edit_posts' );

// Administrators only
$app->route( 'admin', 'admin.php', [], 'manage_options' );
$app->route( 'settings', 'settings.php', [], 'manage_options' );
```

The fourth parameter to `route()` specifies the required capability.

## Custom App Roles

Create app-specific roles that appear in the WordPress user profile:

```php
// Basic app user role
$app->add_role( 'app_user', 'App User', [
	'read' => true,
] );

// Moderator with custom capability
$app->add_role( 'app_moderator', 'App Moderator', [
	'read'         => true,
	'moderate_app' => true,
] );

// Premium user
$app->add_role( 'app_premium', 'Premium User', [
	'read'              => true,
	'access_premium'    => true,
] );
```

Then use custom capabilities in routes:

```php
$app->route( 'moderate', 'moderate.php', [], 'moderate_app' );
$app->route( 'premium', 'premium.php', [], 'access_premium' );
```

### How Custom Roles Work

- Roles are prefixed with your app's URL path to avoid conflicts
- They appear in wp-admin user profiles under your app's section
- Administrators can assign these roles to users
- Users can have multiple roles (WordPress supports this)

## Checking Access in Templates

### Current User Capabilities

```php
if ( current_user_can( 'edit_posts' ) ) {
	echo '<a href="/my-app/create">Create Post</a>';
}

if ( current_user_can( 'manage_options' ) ) {
	echo '<a href="/my-app/admin">Admin Settings</a>';
}
```

### Login Status

```php
if ( is_user_logged_in() ) {
	$user = wp_get_current_user();
	echo 'Welcome, ' . esc_html( $user->display_name );
} else {
	echo '<a href="' . esc_url( wp_login_url() ) . '">Log In</a>';
}
```

## Page caching for private apps

For apps that require a capability, wp-app sends WordPress no-cache headers
and defines `DONOTCACHEPAGE` if it is unset. This happens before
`wp_app_before_access_check`, including for signed-in visitors and login
landing pages. Public apps keep their existing cache behavior.

A cache can serve a previously stored page before WordPress loads. Purge
existing entries for affected URLs when enabling this protection. If a
cache ignores these signals, exclude the private app paths in that cache.

## Handling requests with separate credentials

The `wp_app_before_access_check` action runs for a registered app before
wp-app applies its login or 404 policy. It runs for signed-in visitors too.
It receives the registered app path and the raw `wp_app_request` query
variable. Route matching has not run yet.

Check the app path first, then validate the requested resource and its
credentials independently. For example, a password-protected download can
send its own response and exit. Returning from the callback leaves all
normal access checks in place. The action grants no WordPress capabilities.

Plugins supporting older bundled copies can check
`defined( 'WpApp\Registry::BEFORE_ACCESS_CHECK' )` before registering.

## Access Denied Behavior

When a user lacks the required capability:

- **App-wide restriction**: User sees the WordPress login page (if not logged in) or a permission denied message
- **Per-route restriction**: Route returns a 403 status

## Combining with Masterbar

Menu items are only shown to users who can access the app:

```php
$app->require_capability( 'edit_posts' );

// These menu items only appear for users with edit_posts capability
$app->add_menu_item( 'dashboard', 'Dashboard', home_url( '/my-app/dashboard' ) );
```

## Multi-App Access

When running multiple WpApp instances, each can have different access requirements:

```php
// Public app
$public_app = new WpApp( __DIR__ . '/templates/public', 'public', [
	'require_login' => false,
] );
$public_app->init();

// Members-only app
$members_app = new WpApp( __DIR__ . '/templates/members', 'members', [
	'require_login' => true,
] );
$members_app->init();

// Admin app
$admin_app = new WpApp( __DIR__ . '/templates/admin', 'admin-panel', [
	'require_capability' => 'manage_options',
] );
$admin_app->init();
```

## REST API Access Control

`require_login` / `require_capability` gate the app's **front end** — its routes and
templates. They do **not** gate the WordPress REST API, because the REST API is not
part of your app: it is a second, independent door into the same data, served by
WordPress core at `/wp-json/`. Whenever your app stores data in a custom post type
or taxonomy registered with `show_in_rest => true` (which the block editor
requires), that door is open too, and it needs its own lock.

The framework provides that lock, but it cannot know which types are yours: tell
it with the `post_types` / `taxonomies` app options (described below). For a type
you also register with `show_in_rest => true`, this gates its REST reads with the
app's capability. Treat REST access as part of the app's access design, not an
afterthought: for each post type and taxonomy the app registers, decide who may
read it over REST and declare it accordingly.

### What WordPress protects by default

Core's REST API was designed for a public blog, where published content is meant to
be seen by everyone. So the rule is simple:

- **Writes** are always checked against the user's capabilities.
- **Reads** of anything *published* are open to everyone, logged in or not.

For a private app that is the wrong default: an app record — a note, a trip, a
contact — is usually published the moment it is created, so to core it is public.

Three things about this are easy to get wrong:

1. **`public => false` doesn't help.** REST exposure is controlled by
   `show_in_rest` only. A post type hidden from the front end, search and the admin
   menu is still fully listed at `/wp-json/wp/v2/<type>`.
2. **You can't just turn `show_in_rest` off**, because the block editor needs it to
   load and save. Gate the reads instead of removing them.
3. **Post meta follows the post.** A meta field registered with `show_in_rest =>
   true` is readable by anyone who can read the post; its `auth_callback` only
   applies to writes.

So an app whose front end is login-only still leaks its notes/recipes/records over
REST unless the REST layer is gated too.

### Declaring the app's types

List the post types and taxonomies the app owns in its config, and register them
with `show_in_rest => true` yourself (the block editor needs this on anyway). The
framework then gates their REST reads with the app's capability and injects its
gated controller — the `register_post_type()` / `register_taxonomy()` calls need
no `rest_controller_class` of their own:

```php
$app = new WpApp( __DIR__ . '/templates', 'notes', [
    'require_capability' => 'read',
    'post_types'         => [ 'note' ],
    'taxonomies'         => [ 'note_tag' ],
] );

add_action( 'init', function () {
    register_post_type( 'note', [
        'public'       => false,
        'show_in_rest' => true,
        'supports'     => [ 'title', 'editor', 'author', 'custom-fields' ],
    ] );
    register_taxonomy( 'note_tag', 'note', [ 'public' => false, 'show_in_rest' => true ] );
} );
```

Declaring a type here never turns `show_in_rest` on by itself — that stays your
call in `register_post_type()` / `register_taxonomy()`. A type you keep closed to
REST (no `show_in_rest`) is unaffected by declaring it: nothing opens up, so it's
safe to declare purely for the dock-hiding benefit below even when the type has no
REST endpoint of its own.

The capability is the one the app requires: `'read'` for a login-only app
(`require_login => true`, the default), `'edit_posts'` for an editor-only app, and
so on. A public app (`require_login => false`) gates its types to logged-in users.
After this, anonymous reads return `401`; a logged-in user without the capability
gets `403`. The block editor keeps working, since it reads as a logged-in user.

To give a type a capability different from the app's, use the map form:

```php
'post_types' => [
    'note'    => 'read',          // any logged-in reader
    'invoice' => 'manage_options', // administrators only
],
```

Declaring types this way also marks them as app-owned for launchers: OpenStation
hides their admin menus from its dock, because the app window is where that content
is managed (see [Launcher Integration](configuration.md#launcher-integration)). That
benefit only matters for a type with `show_ui => true` — a `show_ui => false` type
has no admin menu to hide in the first place, but declaring it is still harmless.

### Gating a type by hand

`WpApp\Rest\Access` is the layer behind the config option, and can be called
directly — for a type registered outside the app's config, or when you need the
per-object form below. `Access::protect_post_type()` / `Access::protect_taxonomy()`
record the required capability and return the gated controller class:

```php
use WpApp\Rest\Access;

add_action( 'init', function () {
    register_post_type( 'note', [
        'public'                => false,
        'show_in_rest'          => true, // needed for the block editor
        'rest_controller_class' => Access::protect_post_type( 'note', 'read' ),
    ] );
} );
```

Pass `null` as the capability to require only that the caller be logged in.
(Requires this plugin to depend on `akirk/wp-app ^1.5` or newer, where
`WpApp\Rest\Access` exists.)

### Per-object capabilities (meta caps)

Single-item reads are checked **with the object id**, so you can gate on a
WordPress *meta* capability and let your existing `map_meta_cap` rules (ownership,
share tokens, …) apply to REST automatically. Pass the meta cap as the item
capability and a coarser primitive cap for the collection (which has no id):

```php
// Item read -> current_user_can( 'read_trip', $trip_id ) -> your map_meta_cap.
// Collection -> current_user_can( 'read' ) (login-level; a listing can't be
// per-object at the permission stage).
Access::protect_post_type( 'trip', 'read_trip', 'read' );
```

With a single primitive capability (e.g. `'read'`) the collection capability
defaults to the same value, so most apps pass just one.

**Compliance check:** every app-owned post type / taxonomy registered with
`show_in_rest => true` should be listed in the app's `post_types` / `taxonomies`,
or wire its `rest_controller_class` through `Access::protect_post_type()` /
`Access::protect_taxonomy()`. Auditing a plugin is then a grep: each
`show_in_rest` registration should match one of those (minus any type deliberately
left public).

### Deliberately public reads (share links)

If an app intentionally exposes some objects anonymously — e.g. a share-token
link — opt back in with the `wp_app_rest_public_read` filter, which runs before the
gate denies the request:

```php
add_filter( 'wp_app_rest_public_read', function ( $allow, $object_name, $request ) {
    if ( 'trip' === $object_name && my_app_request_has_valid_share_token( $request ) ) {
        return true;
    }
    return $allow;
}, 10, 3 );
```

Keep the default (`false`) for everything else so app data stays private.


### Uploads attached to app records

Use standard WordPress upload APIs and attach uploads to an app-owned CPT record:

```php
$attachment_id = media_handle_upload( 'file', $record_id );
```

Check that the uploader may edit the target record before accepting the upload.
For sideloads, pass the record ID to `media_handle_sideload()` in the same way.
No ownership tags or special upload helper are required.

Attachments inherit the REST read restriction of their app-owned parent. This
covers individual media reads, embedded media requests, media collections and
REST post search. Unattached uploads and attachments to other post types retain
normal WordPress behavior. Attach the upload when creating it; an unattached
upload is outside this protection until a parent is assigned.

CPT collections and REST post search exclude records that fail their individual
read capability before pagination, so pagination totals also exclude them. For
arbitrary per-record capability mappings this requires checking matching
candidates. Queries retain their search, author, parent, include, status and
taxonomy/meta constraints; unrelated post types are skipped. Candidates are
fetched in batches of 200 using only IDs (and parent IDs for attachments). Broad
queries can still require many capability checks and a large exclusion list.

The route-level read gate also covers explicit custom controllers on the post
type's registered REST namespace/base, including revision routes. Custom collection
controllers must use the standard `rest_{$post_type}_query` filter (or call
`Access::filter_rest_query()` themselves); arbitrary custom endpoints and queries
must enforce their own permissions. Core write permissions remain in place.

Upload filenames, directories and direct file URLs are unchanged. Anyone with a
file URL can still download it. This feature restricts REST discovery; it does
not make the files private or change attachment pages, feeds or sitemaps.

To run the REST integration fixture in a fresh WordPress Playground installation
from the repository root:

```sh
npx @wp-playground/cli run-blueprint --mount "$PWD:/wp-app" --blueprint tests/integration/rest-access.blueprint.json
```

The fixture creates test users, records and attachments in the isolated site.


## Related Documentation

- [Configuration](configuration.md) - Access control config options
- [Routing](routing.md) - Per-route capabilities
- [BaseApp Pattern](baseapp.md) - Organized access control setup
- [Abilities](abilities.md) - Reusing the app capability in ability permission callbacks

### Add content to the app snippet page

With “Show page with app snippet” enabled, wp-app renders the introduction and
login link using the active WordPress theme. Between them it fires
`wp_app_login_landing_content`, passing the app URL path. Apps can register an
action to print additional content, such as a sharing password form:

```php
add_action( 'wp_app_login_landing_content', function ( $app_path ) {
    if ( 'my-app' !== $app_path ) {
        return;
    }
    // Print the app's additional markup here, escaping dynamic values.
} );
```

Register the callback only when the feature is available. The framework owns the
page and its presentation; injected markup inherits the theme's styles. The
normal access setting still decides whether to render the snippet page, redirect
to login, or return 404. Apps remain responsible for validating their forms and
authorizing any access they grant.
