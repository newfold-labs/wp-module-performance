---
name: wp-module-performance
title: Changelog
description: Notable changes by release.
updated: 2026-12-30
---

# Changelog

## Unreleased

### Fixed

- **Cache buttons and Cloudflare**: when a plugin enables the `cloudflare` cache type, "Purge All", "Purge This Page" and "Clear Cache" now send one Cloudflare purge ([DEVSUP-157910](https://newfold.atlassian.net/browse/DEVSUP-157910)). Enabling that type no longer causes a fatal error, and purges go to `cachepurge.unifiedlayer.com`. Post, term, comment and menu changes send one too when Endurance Page Cache does not.
- **Comments and Cloudflare**: this module now also purges when a comment on a public post is approved, hidden or edited, and no longer when one arrives as spam or is held.
- **Post updates and Cloudflare**: the year archive is now requested at its real address (`/2026/`, not `/26/`). Publishing a post whose type is no longer registered causes no PHP warning.

### Security

- The "Purge All" and "Purge This Page" links now carry a nonce, so another site cannot trigger a purge through a logged-in administrator.
- Update `predis/predis` from 3.8.0 to 3.8.1 to fix [GHSA-wv76-v8xg-gx83](https://github.com/predis/predis/security/advisories/GHSA-wv76-v8xg-gx83), and allow later 3.x releases instead of pinning one version.

### Removed

- **Jetpack Boost integration** from the Performance admin UI and module bootstrap ([PRESS0-5232](https://newfold.atlassian.net/browse/PRESS0-5232)).
  - Removed Advanced settings block, `sdk.jetpackboost` runtime data, `/newfold-performance/v1/jetpack/*` REST routes, and fresh-install auto-install of Jetpack Boost.
  - **Migration:** Critical CSS, minify, and defer-JS settings are managed in **Jetpack Boost** (`wp-admin/admin.php?page=jetpack-boost`) when that plugin is installed. Site Health checks may still read Jetpack Boost options when the plugin is active.
