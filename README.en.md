# WanYesea-AI

[![WordPress](https://img.shields.io/badge/WordPress-7.0%2B-21759B?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Version](https://img.shields.io/badge/version-1.6-0f766e)](https://github.com/li1023qwq/WanYesea-AI/releases)
[![WordPress AI](https://img.shields.io/badge/WordPress%20AI-Connectors-155e75)](https://github.com/WordPress/ai)
[![Release](https://img.shields.io/github/actions/workflow/status/li1023qwq/WanYesea-AI/release.yml?label=release)](https://github.com/li1023qwq/WanYesea-AI/actions)

**[ 简体中文 ](./README.md)**

![WanYesea-AI](assets/readme-banner.svg)

**WanYesea-AI** extends the [WordPress 7.0 AI stack](https://github.com/WordPress/ai) with upstream providers, outbound relays, an inbound gateway, model routing, AI drafts, comment replies, and Zibll AI SEO integration. The plugin version is **1.6**. Its Zibll **9.2** integration has been reviewed against local theme source, but still needs live-site regression testing.

## Features

- Centralized API keys and relay base URLs; rewrites official outbound URLs when relay is enabled.
- OpenAI text uses `chat/completions` for compatibility with One API / New API gateways.
- Environment variables / `wp-config` constants take precedence (`WANYESEA_AI_*_API_KEY`).
- **Outbound relays and inbound gateway**: One API / New API relays join provider routing; the site gateway issues access keys for external clients.
- Local model pool, `/models` fetch, capability tags (text / vision / image).
- Image flow: `chat/completions` first, `images/generations` fallback.
- Built-in text / image test lab and environment probes.
- Runtime zh_CN overlay for the official `ai` plugin 1.5.0 (1482 strings, gettext + `wp.i18n` + DOM mutation observer).
- GitHub Releases auto-update ([li1023qwq/WanYesea-AI](https://github.com/li1023qwq/WanYesea-AI)).
- **AI post draft**: batch-generate Zibll-formatted drafts from **Posts → All Posts → AI Draft**; async background generation with optional AI notice on the frontend.
- **AI comment reply**: auto-reply after comment approval using post context; skip Zibll quick-reply phrases and custom blocklist; optional AI badge in comments.

## Screenshots

<details>
<summary>Show historical UI screenshots (may differ from version 1.6)</summary>

![Historical UI screenshot](assets/screenshots/20260521195621410-ScreenShot_2026-05-21_195239_833.png)
![Historical UI screenshot](assets/screenshots/20260522214129249-image-103.png)
![Historical UI screenshot](assets/screenshots/20260521195621444-ScreenShot_2026-05-21_195350_307.png)
![Historical UI screenshot](assets/screenshots/20260522214242480-image-105.png)
![Historical UI screenshot](assets/screenshots/20260522214418532-image-106.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_125213_040.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_125327_096.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_125357_551.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_130659_436.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_161958_616.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_163029_744.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_163915_065.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_165514_449.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_170638_499.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_174312_796.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_192723_697.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_191156_575.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_191401_506.png)
![Historical UI screenshot](assets/screenshots/ScreenShot_2026-05-23_191431_802.png)

</details>

## Requirements

| Item | Minimum |
|------|---------|
| WordPress | 7.0+ |
| PHP | 7.4+ |
| Theme / UI | Built-in admin UI; no CSF dependency. Zibll 9.2 integration still requires live-site regression testing. |
| Dependency | Official [WordPress AI plugin](https://github.com/WordPress/ai) |

## Usage

### 1. Install

Install and activate the **WordPress AI plugin** and **WanYesea-AI**.

### 2. Configure upstream providers

Open **WanYesea-AI → Providers**, check the environment status, and enter the required vendor API keys. Add an outbound relay with its Base URL for One API / New API. Fetch and test models, then set defaults under **Routing**.

### 3. Enable experiments

In WordPress **Settings → AI**, enable the experiments you need.

### 4. Inbound gateway (optional)

Under **Gateway**, enable the endpoint and create an access key. External clients use the displayed Base URL, key, and model ID. The plaintext key is shown only once; store it securely.

### 5. Interface i18n (optional)

Under **Interface i18n**, enable the zh_CN overlay for the AI admin UI.

### 6. AI post draft (v1.2.4+)

1. Configure the frontend AI notice under **WanYesea-AI → Features** (optional).
2. Open **Posts → All Posts**, click **AI Draft**, enter prompt/keywords and pick a model.
3. Submit and leave the page—drafts are generated asynchronously in the background.

### 7. AI comment reply (v1.2.4+)

1. Enable auto-reply under **WanYesea-AI → Features**; set author identity and block rules.
2. After a comment is approved, the plugin replies asynchronously as the post author (or a chosen user).
3. Zibll quick-reply phrases and custom blocklist are skipped; use **AI Reply** in the admin comment list for manual retries.

### 8. Zibll AI SEO (v1.2.5+)

With the Zibll theme’s **custom SEO fields** and **AI SEO** enabled, **Generate SEO with AI** on post/term edit screens is enhanced by this plugin: one request produces title, keywords, and description (JSON batch), compatible with OpenAI relay, custom Connectors, outbound relays, and providers configured on WordPress **Settings → Connectors**. If **WanYesea-API** is installed, mobile apps can use the same logic via REST `ai-seo/generate`.

**Zibll 9.2 verification checklist:** On a test site, check post and term SEO generation, normal and forum quick-reply blocking, AI draft subtitles, the block editor, and native theme behavior after deactivating this plugin. These runtime checks are still pending; the integration has only been reviewed against source.

## Admin sections

| Section | Description |
|---------|-------------|
| Getting Started | Environment notes and workflow |
| Providers | Vendor accounts, outbound relays, and models |
| Gateway | Inbound endpoint, access keys, and recent calls |
| Routing | Text / image defaults and override rules |
| Features | AI drafts, comment replies, and AI notice |
| Interface i18n | zh_CN overlay toggle |
| Diagnostics | Text / image tests |
| Backup & Import | Export / restore settings |
| Changelog | Version history and GitHub updates |

## Architecture

```mermaid
flowchart LR
    subgraph WP["WordPress 7.0"]
        AI["Official AI Plugin"]
        CON["Connectors"]
    end

    subgraph WYA["WanYesea-AI"]
        PRO["Providers / outbound relays"]
        ROUTE["Model routing"]
        GW["Inbound gateway"]
        FEATURE["Drafts / replies / SEO"]
    end

    CLIENT["External clients"]
    VENDOR["Vendor APIs / One API / New API"]

    AI --> CON
    PRO --> CON
    PRO --> ROUTE
    CLIENT --> GW --> ROUTE
    FEATURE --> ROUTE
    ROUTE --> VENDOR
```

## Environment variables (optional)

In `wp-config.php`; they **override** stored options:

```php
define('WANYESEA_AI_OPENAI_API_KEY', 'sk-...');
define('WANYESEA_AI_GITHUB_TOKEN', 'ghp_...'); // optional
```

Pattern: `WANYESEA_AI_{PROVIDER}_API_KEY` (uppercase provider ID with underscores).

## Release workflow

Before releasing, align the plugin header, changelog, and Release tag, and run the Zibll 9.2 live-site regression checks. Pushing a `v*` tag triggers the GitHub Actions release build; sites receive updates under **Plugins**. Historical development entries are now listed under `1.5.x`. Check the actual versions of existing GitHub Releases before publishing to avoid misleading update prompts.

Local zip (respects `.distignore`; omits README, screenshots, i18n build scripts, etc.):

```powershell
.\scripts\build-release.ps1
```

Edit **`.distignore`** at the plugin root to add or remove excluded paths.

## FAQ

<details>
<summary><strong>Settings page missing or unstyled?</strong></summary>

Enable **WanYesea UI** for the unified card settings UI. The old Settings → AI Test page redirects to this plugin’s **AI Test** tab.
</details>

<details>
<summary><strong>Relay lists models but tests fail with "No models found"?</strong></summary>

With relay enabled, tests use the HTTP `/models` list. Verify the base URL and exact model IDs from your gateway.
</details>

<details>
<summary><strong>No GitHub Release yet?</strong></summary>

Push code and tag: `git tag vX.Y.Z && git push origin vX.Y.Z`. Actions uploads `WanYesea-AI.zip` automatically.
</details>

## Links

- Repository: [github.com/li1023qwq/WanYesea-AI](https://github.com/li1023qwq/WanYesea-AI)
- Author: [li1023.com](https://li1023.com/)
- WordPress AI: [github.com/WordPress/ai](https://github.com/WordPress/ai)
- Zibll theme: [zibll.com](https://www.zibll.com/)

---

<sub>Copyright © WanYesea · <a href="https://li1023.com/">li1023.com</a> · <a href="./README.md">简体中文</a></sub>
