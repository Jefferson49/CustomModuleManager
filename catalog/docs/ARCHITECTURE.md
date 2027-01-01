# How the catalog works

One list of webtrees custom modules, kept up to date by a job, read by everyone:
Custom Module Manager, the modules page, anyone else. Nobody keeps data in two places.

```
registry/modules/*.json ──┐
(what never changes,      │
 list maintainer's data)  ├──► job (every 3 hours) ──► config: catalog/modules.json
                          │    tools/catalog              config: custom_module_list.json
module repositories ──────┘                               catalog/screenshots/…
(composer.json at the latest                              catalog/report.md
 release, screenshots, stars,                             catalog/suggestions/…
 releases, downloads)
```

## 1. Registration: only what never changes

One file per module in `catalog/registry/modules/`, named after the package (`owner__repo.json`):

| Field | |
|---|---|
| `package` | Composer-style name, e.g. `schoaf/webtrees-family-health` |
| `module_name` | webtrees' name of the module = installation folder in `_…_`, e.g. `_family-health_` |
| `repository` | URL on GitHub or Codeberg (other hosts: list data only) |
| `maintainer` | GitHub owner who looks after the entry (optional) |
| `added` | Day the module joined the list |
| `install` | What Custom Module Manager needs to install it (`update_service`, `tag_prefix`, `no_release`, `default_branch`, `is_theme`, `install_clean` …) – passed on unchanged |

A new module is added by a pull request with this file. The pull request is checked
automatically (`python -m tools.catalog validate`).

## 2. Everything that changes lives in the module's repository

The author keeps it in the module's `composer.json`, read **at the latest release tag**, so
the data always matches the released version:

```json
{
  "name": "someone/webtrees-example",
  "description": "What the module does, in one or two sentences.",
  "type": "webtrees-module",
  "license": "GPL-3.0-or-later",
  "authors": [{ "name": "Some One", "homepage": "https://github.com/someone" }],
  "homepage": "https://github.com/someone/webtrees-example",
  "conflict": { "fisharebest/webtrees": "<2.2 || >=2.3.0" },
  "extra": {
    "webtrees": {
      "title": "Example",
      "categories": ["charts", "individual"],
      "screenshots": ["docs/screenshot.png", "docs/settings.png"],
      "status": "active"
    }
  }
}
```

| Field | Default when missing |
|---|---|
| `extra.webtrees.title` | the list's title, else the repository name |
| `description` | the list's description, else the repository description |
| `extra.webtrees.categories` | the list's categories, else `general` |
| `extra.webtrees.screenshots` | the list's, else none |
| `conflict` → compatibility | the list's rule for this version, else the rule of the version before |
| `extra.webtrees.status` | `active` (`deprecated` and `inactive` are the others) |

Screenshots are files in the same repository (PNG, JPEG, GIF or WebP, up to 2 MB, up to 5).
The job copies them to `catalog/screenshots/` on the `config` branch, so readers never fetch from the module's host.

For modules without a `composer.json` the job writes a ready-made one to
`catalog/suggestions/` from what the list knows – for a pull request to the module.

## 3. Who wins: author or list maintainer

The list maintainer may edit `list_data` (title, description, categories, screenshots,
status, authors, license, homepage) and the per-version rules in `versions`, and then
sets `last_updated`. When the module's `composer.json` changed in a commit newer than
`last_updated`, the module's data replaces the entry's – including the status: a new
commit is a sign of life. Otherwise the list's data stays. Gaps are filled from the other
source, then from the defaults. The entries taken over from Custom Module Manager's list
have no `last_updated`, so a module that has (or gets) a `composer.json` replaces them.

**Compatibility is the exception.** A rule the list has for a version stays. It was found in
a test installation (for example of webtrees 2.3-dev), or it already takes the author's rule
of that release into account. If the author's `composer.json` at that release says something
else, the report shows a warning. The author's rule applies to versions the list has no rule
for – usually the next release.

## 4. Categories are fixed

`catalog/registry/config.json` lists them. Authors choose up to three, the first is the main one;
an unknown value becomes `general` and is reported. Each category names the Custom Module
Manager categories it replaces, so its current values are understood.

## 5. Active or not

| | |
|---|---|
| `activity` | from the repository: `active` (push or release in the last 12 months), `quiet` (1–3 years), `dormant` (longer, or archived) |
| `status` | from the author or the list: `active`, `deprecated`, `inactive` |

## 6. The job

`.github/workflows/catalog.yml` runs on `main` every 3 hours, on changes to the registry and by hand:

1. tests and registry check (also on every pull request);
2. `python -m tools.catalog build` – per module the repository, its releases, the
   `composer.json` at the latest release and its commit date, the screenshots;
3. commits `custom_module_list.json` and `catalog/` to the `config` branch when something changed.

Robustness:

- A module whose repository can't be read keeps its last good data (marked in the report).
- Retries with back-off for timeouts and server errors; on a rate limit the remaining
  modules keep their last data instead of failing.
- Conditional requests (ETag): unchanged repositories cost no API requests.
- If more than a quarter of the modules fail, nothing is written – a GitHub outage can't
  empty the catalog.
- One broken module (invalid `composer.json`, missing screenshot, odd tag) only produces a
  warning in `catalog/report.md`.
- Output is deterministic: no change, no commit.

## 7. Files for readers

| File | For |
|---|---|
| `catalog/modules.json` | the modules page and anyone else: one entry per module with title, description, authors, categories, screenshots, status, activity, latest release, version history with rules, compatible webtrees series, stars, downloads |
| `custom_module_list.json` | Custom Module Manager, in the format it reads today (`packages` → versions with `conflict` and `extra.custom-module-manager`); stars, downloads, release tags, categories, screenshots and status in `extra.catalog` |
| `catalog/report.md` | the list maintainer: warnings and modules without `composer.json` |

### Custom Module Manager's list

Written as Custom Module Manager's own generator writes it, so diffs stay small:

- 4 spaces, `\u` escapes, keys in the order of `sortComposerJsonData` (`version`, `time`, `conflict`, … first).
- The newest version starts from its entry in the current list (for a new release: the newest
  listed entry), so nothing gets lost (`disclaimer`, authors' roles, …). The module's
  `composer.json` at the release tag replaces what it contains. Then `version`, `time`
  (`published_at` of the release), `conflict`, `name`/`description`/`authors` if missing, and `extra`.
- Older versions keep their entry from the last list unchanged.
- A version is dropped when its webtrees rule equals the rule of the next newer version
  (as `removeEarlierVersionsWithSameConflictRule`) – the list keeps the compatibility of
  former releases without listing every release.
- A version without a rule takes the rule of the version before it.
- Alpha, beta, rc and dev releases are never added. A release lower than a version the list
  already has (a fix for an older line, a tag behind the module's own version) is not added either.
- `downloads`: the most downloads of the last 3 releases; `tags`: the last 10 release tags.

All on the `config` branch. Custom Module Manager keeps reading `custom_module_list.json`
from there – nothing changes in the module.
