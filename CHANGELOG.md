# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Pending entries for the next release live as individual files under
[`.github/changelog/`](.github/changelog/) and get rolled up into a new
version section by `composer changelog:write` at release time.

GatherPress Alpha tracks the GatherPress core plugin's version in lockstep —
every GatherPress release has a matching GatherPress Alpha release that ships
the migration code needed to bridge breaking changes between versions. This
plugin is a temporary developer companion that goes away at GatherPress 1.0.0.

## [0.37.4] - 2026-12-28
### Changed
- Track the GatherPress 0.37.4 patch release, which the plugin is version-locked to.

## [0.37.3] - 2026-12-21
### Fixed
- Add the 0.37.3 migration that keeps one `gatherpress_enable_rsvp` row for each post, the last one added, so events copied by a duplicate or import tool can be saved in the block editor again. [#144]

## [0.37.2] - 2026-12-12
### Changed
- Track the GatherPress 0.37.2 patch release, which the plugin is version-locked to.

## [0.37.1] - 2026-12-05
### Changed
- Track the GatherPress 0.37.1 patch release, which the plugin is version-locked to.

## [0.37.0] - 2026-11-27
### Security
- The Fix button on the Alpha screen requires a valid nonce from administrators too, so a cross-site request can no longer run the fixes. [#124]

## [0.36.2] - 2026-11-07
### Changed
- Track the GatherPress 0.36.2 patch release, which the plugin is version-locked to.

## [0.36.1] - 2026-10-24
### Changed
- The Alpha screen names each breaking-changes section by its exact version, such as "Version 0.36.0 Breaking Changes", since 0.36.1 now has a section of its own. [#113]

### Fixed
- Add the 0.36.1 migration for password-protected venues: rename venue terms saved with a "Protected: " or "Private: " prefix, clear the location copied from a protected venue onto its events, past events included, and mark the venue's own location not public. [#108]
- Add the 0.36.1 migration for the network-level copies of the RSVP settings on multisite. The 0.35.0 pass only normalized each site's own RSVP Mode and cleanup values, so a network that kept them still held the pre-0.35.0 values, which turned RSVP on for every event on subsites inheriting them and kept RSVP cleanup from being scheduled. [#107]
- The 0.36.1 migration also marks the location of password-protected events as not public, past events included, keeping the location itself. [#112]
- The 0.36.1 migration keeps the event locations it clears from a password-protected venue, so GatherPress 0.36.1 can give them back if the venue's password is removed. [#110]

## [0.36.0] - 2026-10-16
### Added
- Add the 0.36.0 migration for the settings and event meta that GatherPress renamed. It moves the thirteen renamed settings and the two renamed post meta keys to their current names, covers the network-level copies on multisite that a per-site pass cannot reach, and drops the literal "to" separator that Event Date blocks saved under the old default so those blocks go back to showing a translated separator. [#85]

### Changed
- Show a version's compatibility updates as Applied once they have run at the exact installed version, so the pending notice clears after Apply Updates on a pre-release and comes back when the next one is installed. [#95]

### Fixed
- Fix compatibility updates staying Pending after a run on sites where another plugin adds its own plugin headers, and reload the Alpha screen after Apply Updates so the badges reflect the finished run. [#93]
- Run compatibility updates on every site in a multisite network instead of stopping at the first 100, and report how many sites the WP-CLI command updated. [#96]

## [0.35.4] - 2026-09-17
### Changed
- Track the GatherPress 0.35.4 patch release, which the plugin is version-locked to. [#83]

## [0.35.3] - 2026-09-04
### Changed
- Track the GatherPress 0.35.3 patch release, which the plugin is version-locked to. [#77]

## [0.35.2] - 2026-08-16
### Changed
- Track the GatherPress 0.35.2 patch release, which the plugin is version-locked to. [#70]

## [0.35.1] - 2026-08-14
### Changed
- Track the GatherPress 0.35.1 patch release, which the plugin is version-locked to. [#68]

## [0.35.0] - 2026-08-10
### Added
- Add the 0.35.0 migration for the RSVP settings vocabulary. Stored values on the RSVP settings page are normalized to the enabled/disabled scheme: `rsvp_mode` moves from all_on/per_event_on/per_event_off to enabled/per_event_enabled/per_event_disabled (Disabled unchanged), and `rsvp_cleanup_switch` moves from off/on to disabled/enabled. Absent or already-migrated values are left untouched, so the pass is idempotent. [#53]
- Add the 0.35.0 migration for the Venue Map block's new sizing model: saved numeric heights move to the core dimensions support (`style.dimensions.height` px strings) and saved widths are removed entirely — the map now always fills its container, with alignments providing larger layouts. Sweeps all post types, templates, reusable blocks, block widgets, and RSVP serialized inner blocks. [#52]
- Add the 0.35.0 migration removing stored constrained inner layouts from Venue blocks now that the block defaults to flow; older versions never applied the venue's inner layout on the frontend, so removing these keeps existing sites rendering unchanged while the editor stops constraining venue contents. [#52]
- Add the 0.35.0 migration replacing the deprecated `gatherpress/icon` block with the WordPress 7.0 `core/icon` block across all post types, templates, reusable blocks, block widgets, and RSVP serialized inner blocks, preserving icon choice, size, color, alignment, anchor, classes, and margins. [#50]
- Show an admin notice while compatibility updates are pending, linking straight to the Alpha screen. Alpha still only migrates when an administrator runs it, since it rewrites saved post content, but nothing previously told you a run was waiting. Detected by comparing the recorded run version against the running plugin version, so the notice clears itself once the updates are applied. [#62]

### Changed
- Require WordPress 7.0, matching the floor GatherPress 0.35.0 raised. [#64]

### Fixed
- Boot from the gatherpress_loaded action so a site no longer fatals when GatherPress fails its own requirements check. [#54]
- Keep author-set layout values when migrating Venue blocks off the constrained default. The 0.35.0 venue layout pass dropped the whole `layout` attribute, discarding `contentSize`, `wideSize`, and `justifyContent` alongside the `type`; only the `type` is removed now, so the block still falls back to flow and renders exactly as before while those values survive for anyone who re-enables the content-width toggle. [#60]

## [0.34.0] - 2026-07-10
### Security
- Removed malicious files that had been injected into the repository: a JavaScript loader disguised as `public/fonts/fa-solid-400.woff2` (detected by antivirus as `Trojan:JS/PolinRider`), a `.vscode` task that auto-ran it when the folder was opened in VS Code, and a cover-story `public/fonts/README.md`. The payload only executed in a developer's editor on folder open and was never loaded or run by WordPress at runtime. The original 0.34.0-alpha.2 build was affected; this is a clean re-cut. [#40] [#40]

### Added
- Add settings migration so legacy GatherPress settings storage upgrades cleanly into the 0.34.0 flat / config-driven Settings API. [#29] [#36]
- Add `SECURITY.md` documenting the vulnerability reporting process. [#40]
- Adopt the Jetpack changelogger workflow with per-PR `.github/changelog/*` entry files and a rolled-up `CHANGELOG.md`. Add tag-driven release automation that builds a versioned distro zip and attaches it to a GitHub Release (or Pre-Release for alpha/beta/rc tags). Backfills release history from 0.29.0. See `docs/release-process.md`. [#35]
- Migrate legacy venue address data into the WordPress Geodata standard meta keys (`geo_latitude` / `geo_longitude` / `geo_address`) that core GatherPress 0.34.0 now publishes. [#30] [#36]
- Migrate the legacy `gatherpress_venue_information` JSON blob into the individual post-meta keys (address, phone, website, latitude, longitude, plus the structured-address fields) that GatherPress 0.34.0 expects for block bindings. [#32] [#36]

### Changed
- Only render the Alpha tab on the Network admin when WordPress is running in multisite mode. Single-site installs see it under the regular Events settings as before. [#31] [#36]
- Ship `SECURITY.md` in the distributed plugin. The release workflow now copies it into the GitHub release zip, and a `package.json` `files` list adds it to the `npm run plugin-zip` output (`wp-scripts plugin-zip` ignores `.distignore`). [#44]

### Fixed
- Distro zip now extracts as `gatherpress-alpha/` instead of `gatherpress-alpha.<version>/` so WordPress installs the plugin to the correct directory and Alpha's version-match guard against core GatherPress works as expected. wp-scripts plugin-zip was producing a flat zip without the wrapping folder; the release workflow now constructs the zip manually with the expected layout. [#37]
- Fix the self-closing `gatherpress/venue` block migration silently skipping blocks that carry non-default attributes (e.g. `mapZoomLevel`, `mapType`), by broadening the SQL pre-filter and letting the existing parsed-block check do the real matching. [#45]
- Fix the `Commands\\Cli` autoload path so `wp gatherpress alpha fix` and other WP-CLI commands resolve correctly. [#34] [#36]
- Refuse activation when a duplicate GatherPress Alpha folder is on disk, mirroring the coexistence guard core GatherPress ships. Prevents silent class collisions when WordPress includes both copies during activation. [#33] [#36]

## [0.33.3] - 2026-02-16

Maintenance release tracking GatherPress 0.33.3.

## [0.33.2] - 2026-02-08

Maintenance release tracking GatherPress 0.33.2.

## [0.33.1] - 2026-01-30

Maintenance release tracking GatherPress 0.33.1.

## [0.33.0] - 2026-01-10
### Added
- Migration scripts for the Add to Calendar block update shipping in GatherPress 0.33.0. [#13]
- Anonymous and guest block migration scripts so events created against pre-0.33 RSVP blocks pick up the new V2 templates. [#15]
- HTML class-name migration script to align legacy block markup with the new component-style class naming. [#16]
- Plugin version-tracking system so the Alpha migration runner knows which migration steps have already been applied. [#19]
- `uninstall.php` so removing the plugin cleans up its option storage. [#20]

### Changed
- Drop the standalone `gatherpress` option in favor of namespaced storage. [#14]

## [0.32.3] - 2025-07-09

Maintenance release tracking GatherPress 0.32.3.

## [0.32.2] - 2025-05-01

Maintenance release tracking GatherPress 0.32.2.

## [0.32.1] - 2025-04-23

Maintenance release tracking GatherPress 0.32.1. [#12]

## [0.32.0] - 2025-04-12
### Changed
- Remove hardcoded test links from the Login and Registration URL handling; switch to dynamic resolution. [#9]
- Add URL placeholders for login and registration so the migration script can rewrite legacy values. [#10]

### Fixed
- Version-string correction so the plugin reports the right version in its header. [#11]

## [0.31.0] - 2024-10-04
### Added
- Backfill `datetime` meta on legacy events so the new datetime storage in GatherPress 0.31.0 sees the right values without manual intervention. [#7]

## [0.30.0] - 2024-08-15
### Changed
- Refactor GatherPress Alpha around a `Setup` singleton and the gatherpress autoloader filter — first release of the plugin in its current shape. [#1]

### Fixed
- Guard against fatal errors when GatherPress isn't installed or its version doesn't match Alpha's. [#2]

## [0.29.3] - 2024-06-27

Maintenance release tracking GatherPress 0.29.3.

## [0.29.2] - 2024-06-21

Maintenance release tracking GatherPress 0.29.2.

## [0.29.1] - 2024-06-11

Maintenance release tracking GatherPress 0.29.1.

## [0.29.0] - 2024-06-04

First public release of the GatherPress Alpha companion plugin. Provides a small migration runner that fixes legacy data when GatherPress ships breaking changes — designed to be activated alongside core GatherPress in lockstep with matching version numbers.

[0.37.4]: https://github.com/GatherPress/gatherpress-alpha/compare/0.37.3...0.37.4
[0.37.3]: https://github.com/GatherPress/gatherpress-alpha/compare/0.37.2...0.37.3
[0.37.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.37.1...0.37.2
[0.37.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.37.0...0.37.1
[0.37.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.36.2...0.37.0
[0.36.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.36.1...0.36.2
[0.36.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.36.0...0.36.1
[0.36.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.35.4...0.36.0
[0.35.4]: https://github.com/GatherPress/gatherpress-alpha/compare/0.35.3...0.35.4
[0.35.3]: https://github.com/GatherPress/gatherpress-alpha/compare/0.35.2...0.35.3
[0.35.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.35.1...0.35.2
[0.35.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.35.0...0.35.1
[0.35.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.34.0...0.35.0
[0.34.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.33.3...0.34.0
[0.33.3]: https://github.com/GatherPress/gatherpress-alpha/compare/0.33.2...0.33.3
[0.33.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.33.1...0.33.2
[0.33.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.33.0...0.33.1
[0.33.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.32.3...0.33.0
[0.32.3]: https://github.com/GatherPress/gatherpress-alpha/compare/0.32.2...0.32.3
[0.32.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.32.1...0.32.2
[0.32.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.32.0...0.32.1
[0.32.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.31.0...0.32.0
[0.31.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.30.0...0.31.0
[0.30.0]: https://github.com/GatherPress/gatherpress-alpha/compare/0.29.3...0.30.0
[0.29.3]: https://github.com/GatherPress/gatherpress-alpha/compare/0.29.2...0.29.3
[0.29.2]: https://github.com/GatherPress/gatherpress-alpha/compare/0.29.1...0.29.2
[0.29.1]: https://github.com/GatherPress/gatherpress-alpha/compare/0.29.0...0.29.1
[0.29.0]: https://github.com/GatherPress/gatherpress-alpha/releases/tag/0.29.0
