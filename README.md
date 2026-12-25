# GuideLink

> **Rust migration branch**
> [GuideLink for API 2.1](api2/README.md) provides read-only comparisons and a separate manual sync build with native storage for isolated 1.x editors. The root plugin and instructions below describe the PHP release.

GuideLink is an m3u-editor plugin that matches playlist channels to a guide EPG
and keeps their names, numbers, and groups aligned with provider listings.

## What It Does

- Reuse matching profiles and channel aliases across playlists.
- Fetch Sky Q channels, regional mappings and seasonal names from TV Channel Lists in one request and keep the last validated lineup if a refresh fails.
- Report failures, cache fallback and recovery through m3u-editor's native notifications and alert channels, with persistent duplicate suppression.
- Preview matches and channel changes before applying them.
- [Track Sky service changes](docs/CONFIGURATION.md#sky-service-observations) and keep confirmed streams together through seasonal renames.
- Reject ambiguous source data and stale write plans; retain partial results when a run is cancelled or fails.
- Configure recurring native EPG Maps after matching names to the numbered lineup; m3u-editor maintains EPG associations and programme-guide logo preferences.
- Choose EPG or provider logos while retaining custom logo overrides.
- Keep managed groups stable through imports and optionally disable channels and provider groups without confirmed matches.
- Check channel availability, lost backups, saved stream health and stale measurements.
- Configure m3u-editor's native auto-merge and scrubber settings.
- Protect guide order and channel numbers with profile-managed playlist defaults, with per-setting previews and sorting-conflict reports. Defaults keep group order, disable automatic numbering and enable future live-channel imports; saved overrides remain available.

## Requirements

- An m3u-editor installation with the trusted-local plugin system enabled.
  See [host requirements](docs/INSTALL.md#prerequisites) for compatibility details.
- A playlist and a Guide EPG containing channel numbers and stream IDs for
  validation and consistent auto-merge identifiers.
- Network access from the host/container when using scraper-backed source
  refresh.
- A Scraper API Key entered in **Data → Profiles** when using an API-backed scraper.

## Documentation

| Guide | Use |
| --- | --- |
| [Install](docs/INSTALL.md) | Install, update, verify, and uninstall the plugin. |
| [Configure](docs/CONFIGURATION.md) | First-run flow, profiles, settings, actions, and runtime behavior. |
| [Extend](docs/EXTENDING.md) | Add countries, providers, sources, fixtures, and scraper backends. |
| [Maintain](docs/MAINTAINING.md) | Development, testing, and releases. |
| [Contribute](CONTRIBUTING.md) | Pull request expectations and required checks. |

## Quick Install

Download `guidelink.zip` and `SHA256SUMS` from [GitHub Releases](https://github.com/djrarky/GuideLink/releases).
Verify the ZIP, then open **Extensions → Plugin Installs → Upload Plugin Archive**.
Upload the ZIP, scan it, approve/trust the reviewed files, and enable GuideLink.
See [Install](docs/INSTALL.md) for checksum commands and directory/CLI alternatives.

## First Run

1. Install, trust, and enable the plugin.
2. Create or edit the configuration in **Data → Profiles**.
3. Assign the profile in **Data → Playlists** and enable the assignment.
4. Optionally run **Preview Sync** and inspect **Results** for native settings and channel changes.
5. Use **Run Sync** to apply the profile's native settings and sync channel metadata.

Sync uses the saved profile and only writes changes. It configures m3u-editor's
native auto-merge and scrubber settings, then selects primaries and backups for
confirmed matches using stored stream-health results. It does not start a scan.

Choose **Included alias dataset** in **Data → Alias Sets** to use the included channel
aliases. These are read-only and update with the plugin. For your own aliases,
create a custom set and add entries under **Data → Aliases**. Each entry can belong
to multiple custom sets. Use **Actions → Preview Alias Set** to view a set's aliases.

See [Configure](docs/CONFIGURATION.md) for all settings and actions.

## License

See [LICENSE.md](LICENSE.md).
