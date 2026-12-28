# Release compatibility and upgrade CI

The **Historical releases and upgrade compatibility** job installs real archived wp-app releases alongside the candidate checkout. It runs on pull requests, main pushes, manual dispatches, and the existing weekly schedule, using one PHP version alongside the separate PHP-version matrix.

## Packages and expectations

`tests/integration/release-compatibility.json` pins each historical release to a full commit SHA and records its loading capabilities. The initial set covers:

- `v1.9.2`: Composer files before a bootstrap existed.
- `v2.0.0`: the early provider selector.
- `v2.5.0` and `v2.6.0`: eager loading of a selected provider.

CI exports those commits with their original manifests, sources, and assets. Composer builds a real, relocatable consumer plugin bundle for each. The candidate is assembled as a release-like artifact using its existing `WP_APP_VERSION`; neither historical constants nor the candidate's constant are rewritten. Composer's path-repository version metadata is supplied by the build, matching that declared version.

Equal versions keep the first-loaded copy. There is no expectation that an unversioned commit supersedes an earlier bundle with the same version. Reflection checks distinguish copies even when their version strings match. Historical-first cases retain the pinned loader's original automatic-selection policy; the MU companion is tested separately for explicit candidate pins.

A historical-first Composer registry can allow supplemental files introduced after its release to load from a later bundle. The matrix requires all shared framework classes/functions to come from the expected runtime and reports those supplemental origins explicitly. Candidate-selected scenarios require all framework classes to come from the selected copy. These cases distinguish historical limitations from regressions in the candidate.

## Scenarios

The normal run has 48 checks:

- Each historical release paired with the candidate in both orders.
- Explicit historical-provider selection with the candidate loader first; a pre-bootstrap package remains unavailable as an explicit provider.
- Historical-first startup with an explicit candidate pin through the independent MU companion.
- All six permutations of the oldest pinned release, the latest pinned release, and the candidate.
- For each release: seed two consumers, upgrade only the second bundle, change load order, save a provider, upgrade that provider in place, and deactivate it while its saved selection remains.
- Two equal-version candidate copies, followed by a temporary `>` to `>=` mutation that must fail the origin assertion. The installed fixture is always restored.

Every request starts a fresh, opcache-enabled PHP process and boots WordPress normally. A separate `wp --skip-plugins` process prepares options without accidentally choosing a runtime. The fixture consumers initialize real WpApp instances and extend BaseStorage immediately after their actual Composer autoloaders return.

The checks verify the runtime version, class/function origins, asset URLs, raw app settings, an application table row, WordPress post content, and denied/authorized internal REST requests through the app access policy. Upgrade verification retains data from the earlier process and does not reseed it. The fixture exercises the shared App/Storage contract, not every consumer plugin's custom migrations or templates.

Scheduled runs expand the three-plugin cases to every pair of historical releases plus the candidate: 78 checks with the initial pins. Manual workflow dispatch can select the same expanded matrix with the `extended_release_matrix` input. All cases share one disposable WordPress installation and database, while PHP declarations are isolated per request. A JSON artifact records source commits, versions, each successful scenario, and supplemental legacy origins. A failed request fails the job.

## Maintenance

Add a representative release to the JSON pin list when the loading protocol or supported API changes. Record whether its original bootstrap automatically selects newer same-major releases and whether its manifest supports explicit provider switching. Keep the oldest boundary and recent releases; the scheduled Cartesian expansion grows with the number of pins.

To run in an already provisioned disposable WordPress environment:

```sh
WPAPPS_ISOLATED_TESTS=1 python3 tests/integration/release-compatibility.py --wordpress=/tmp/wordpress-release
```

Use `--extended` for all three-plugin combinations. The default report is `/tmp/wp-app-release-compatibility.json`. Never point this database-mutating test at a live WordPress installation.
