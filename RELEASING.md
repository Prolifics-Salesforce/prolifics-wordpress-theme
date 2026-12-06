# Releasing the Prolifics theme

This repository holds the WordPress theme that runs https://edicvlsi.com/. Pages, articles and settings are not here: they live in WordPress and HubSpot.

## How a change reaches the site

1. Create a branch from `main` and make the change.
2. For a new version, raise the number in three places: `Version:` in `style.css`, `PROLIFICS_VERSION` in `functions.php`, and a new `## x.y.z` section in `README.md` saying what changed.
3. Open a pull request. The **check** job runs: PHP syntax, and the three version numbers must agree.
4. Merge the pull request into `main`. The **deploy** job copies the theme to the server over FTPS. The site clears its page cache by itself within about a minute.
5. If the version number is new, the **release** job tags it (`v1.0.14`) and publishes a release with the theme zip and the notes from `README.md`.

A merge that does not change the version number is still deployed; it just does not create a new release.

## Rolling back

Open the merged pull request on GitHub, click **Revert**, and merge the revert. The previous files are deployed the same way. As a fallback, download the zip of an earlier release and upload it in WordPress under Appearance > Themes > Add Theme > Upload Theme.

## One-time setup

In GitHub, under Settings > Secrets and variables > Actions:

| Kind | Name | Value |
|---|---|---|
| Secret | `FTP_SERVER` | The FTP host name from cPanel |
| Secret | `FTP_USERNAME` | The FTP account, for example `deploy@edicvlsi.com` |
| Secret | `FTP_PASSWORD` | That account's password |
| Variable (optional) | `FTP_DIR` | Folder to deploy into, ending in `/`. Leave unset when the FTP account opens directly in `wp-content/themes/prolifics` |
| Variable (optional) | `SITE_URL` | Address checked after a deploy; defaults to https://edicvlsi.com/ |

In cPanel, create the FTP account with its directory set to `public_html/wp-content/themes/prolifics`, so it can reach nothing else.

Recommended: under Settings > Branches, protect `main` so changes need a pull request and a passing check.

## What is not deployed

`.github/`, `dev/` and this file stay in the repository and are not copied to the server.
