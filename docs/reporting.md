# Voluntary installation reports and public contributions

WP Apps settings offers two distinct choices, both off by default:

- Include the installation in community counts on wpapps.kirk.at.
- Allow an individual app to contribute a described set of public titles and links for catalog moderation.

The reporting form is separate from navigation settings and is never automatically saved. It previews the app identifiers and every public link the app currently offers. Opting into a contribution also covers future links matching its description. App data other than these explicitly selected public fields is excluded.

## Installation identity and lifecycle

The first opt-in creates a random UUID and a 256-bit bearer credential. A report contains protocol version `1`, stable app identifiers, and separately consented public contributions. Counts do not include the site URL, account information, customized app names, local app routes, or WordPress/PHP versions. Requests use `WPApps-Reporting/1` as their User-Agent rather than WordPress's site-identifying default. The receiver can see the connection IP address; its reporting tables do not store it. Web-server access logs are separate from report storage and must be considered when describing privacy.

Reports are sent over HTTPS to `https://wpapps.kirk.at/wp-json/wpapps/v1/reports/{uuid}` with a bearer credential. PUT replaces the report; DELETE removes it. Redirects are disabled so credentials cannot be forwarded elsewhere. The receiver stores only a hash of the credential. A PUT is confirmed only by a `200` response with `{"saved":true}`; withdrawal requires `204`. A missing endpoint or an HTML fallback is a failure, so it cannot make the client forget credentials needed for deletion. Retries reuse the same UUID and do not increment counts.

An hourly WP-Cron task sends a report when it is due: normally weekly, hourly after a failure. Saving the reporting form sends immediately. Disabling reporting stops contributions immediately and requests remote deletion, retaining the credential locally until deletion succeeds. This requires an active WP Apps framework and working WP-Cron. If all apps are removed or the site stops running, the receiver excludes reports after 90 days and periodically deletes them and their links. Do not remove pending-deletion credentials manually.

Changes to public links can take up to a week to reach the catalog; administrators can refresh by saving the reporting form. Revoked collection URLs must independently stop serving public content at the source. Public contributions are a directory of links, never a copy of collection content. Reporting counts are voluntary installation reports, not a measure of active users or verified site ownership. Cloned databases share an installation identity until their reporting credentials are reset.

## Stable app identifiers

Set the catalog slug explicitly when creating the app, especially if its installation directory can vary:

```php
$app = new \WpApp\WpApp( __DIR__ . '/templates', 'my-private-route', [
    'app_name'     => 'Collectibles',
    'reporting_id' => 'collectibles',
] );
```

Otherwise, apps installed under `WP_PLUGIN_DIR` default to their plugin directory slug. No fallback to a local URL path or custom title is used. IDs must match `[a-z0-9][a-z0-9-]{0,79}`. Use the same ID as the catalog entry to show its count there. Unknown app IDs can participate in aggregate counts but have no catalog page.

## Offering optional public links

Apps register contribution definitions with a filter. Registration does not enable reporting. The callback runs for an administrator's preview or for a report that has current consent. It must work without a logged-in user because reports also run in WP-Cron.

```php
add_filter( 'wp_app_reporting_contributions', static function ( $providers ) {
    $providers['collectibles-public-collections'] = [
        'app'         => 'collectibles',
        'version'     => '1',
        'label'       => __( 'Contribute public collection links', 'collectibles' ),
        'description' => __( 'Send publicly listed collection titles and URLs, including future public collections. Private and unlisted collections are excluded.', 'collectibles' ),
        'callback'    => [ \Collectibles\Sharing::class, 'get_reporting_links' ],
    ];
    return $providers;
} );
```

Return an array of `['title' => 'Public coins', 'url' => 'https://example.org/collectibles/coins/']`. Only titles and HTTP(S) URLs are retained; all other fields are discarded. Contributions are limited to the first 50 links per provider and a total 256 KiB report. Return a deterministic order so previews and reports agree. Do not return private or unlisted links, raw posts, owner details, or data requiring the current user's permissions to read. A callback failure aborts the update and preserves the previous remote report for retry.

Keep the provider key stable and increase its string `version` whenever the meaning, source, or scope of contributed data changes. Old consent will then no longer authorize that provider; the administrator must explicitly select it again. Callbacks disappearing or consent being unchecked remove their previous links on the next successful report. Disabling installation reporting also disables all public contributions.

## Receiver

The companion WP Apps Catalog change creates separate installation and contribution tables. Replacements and withdrawals are authenticated and transactional. Unknown callers cannot overwrite an existing report without its credential. New or changed title/URL pairs are pending; catalog administrators approve or reject them under **Tools → WP Apps Contributions**. Unchanged links retain their moderation decision. Removing a link deletes its approval record, so reintroducing it requires review.

Only recent reports count; only approved links from recent reports are public. The app directory and each app page/card show approved public profiles as an avatar stack. Private installation counts are retained by the receiver without being printed as public prose. App pages can show approved links under **From the community**. Zero counts are hidden. The endpoint does not fetch submitted URLs, and moderation does not imply verified ownership. Administrators must inspect sharing intent and destinations before approving.

Do not enable client reporting before deploying the companion receiver. Until then, saved opt-ins will show a failed request and retry later.

## Public profiles and the exact submission preview

Administrators can separately opt in to sharing their own display name and existing avatar image URL, plus an optional link to the site's home page. The settings show the exact display name, image, avatar address and optional site URL before saving. A signed, expiring preview binds those fields to the consenting person; other administrators cannot reuse it to consent on their behalf. The saved snapshot is used for later reports. A later account-name or avatar-address change is not automatically substituted: review the updated preview and save again. Account IDs, login names and email addresses are not included in the public profile payload. Avatar addresses may be hosted by Gravatar and can themselves include an email hash; the address is visible in the preview.

Each administrator's consent is independent. A report can contain up to 20 profiles; the extended report limit is 256 KiB. Withdrawing one profile removes it from the next successful report. Disabling installation reporting withdraws all profiles from that installation. Deleted WordPress accounts cease contributing profiles.

The catalog shows approved profiles as an overlapping avatar row, with names on hover or keyboard focus and a disclosure for additional profiles. Site links exist only when their owner opted in. Private reports do not become public avatar placeholders, and the previous installation-count sentence is no longer displayed. The catalog keeps Pending, Approved and Hidden moderation states. Changes to approved names or avatar addresses require review; Hidden remains hidden through future edits and reports. The receiver never fetches avatar URLs itself; browsers load the submitted images without a referrer. A profile is permission to consider a listing, not a guarantee of publication.

## Disable reporting and all offers site-wide

A plugin or mu-plugin can completely suppress reporting:

```php
add_filter( 'wp_app_reporting_allowed', '__return_false' );
```

This hides the reporting section and opt-in prompts, suppresses payloads and contribution offers, clears the reporting cron task, rejects reporting-settings submissions, and stops all reporting network activity, including queued withdrawals. Saved consent is retained and can resume when the filter permits reporting again. To remove an existing remote report immediately, withdraw it successfully before applying the filter; otherwise the receiver excludes and expires it after 90 days without updates.
