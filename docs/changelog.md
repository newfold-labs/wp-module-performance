---
name: wp-module-performance
title: Changelog
description: Notable changes by release.
updated: 2026-12-14
---

# Changelog

## Unreleased

### Security

- Update `predis/predis` from 3.8.0 to 3.8.1 to fix [GHSA-wv76-v8xg-gx83](https://github.com/predis/predis/security/advisories/GHSA-wv76-v8xg-gx83), and allow later 3.x releases instead of pinning one version.

### Removed

- **Jetpack Boost integration** from the Performance admin UI and module bootstrap ([PRESS0-5232](https://newfold.atlassian.net/browse/PRESS0-5232)).
  - Removed Advanced settings block, `sdk.jetpackboost` runtime data, `/newfold-performance/v1/jetpack/*` REST routes, and fresh-install auto-install of Jetpack Boost.
  - **Migration:** Critical CSS, minify, and defer-JS settings are managed in **Jetpack Boost** (`wp-admin/admin.php?page=jetpack-boost`) when that plugin is installed. Site Health checks may still read Jetpack Boost options when the plugin is active.

### Changed

- **Cache settings**: saving a new cache level or new cache exclusions now clears the page caches, including Cloudflare ([PRESS0-5364](https://newfold.atlassian.net/browse/PRESS0-5364)).
