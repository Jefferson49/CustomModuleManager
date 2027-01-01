# Module catalog

Builds Custom Module Manager's module list every 3 hours from the modules' own repositories.
The workflow [`.github/workflows/catalog.yml`](../.github/workflows/catalog.yml) runs on `main`
and commits the result to the `config` branch:

- `custom_module_list.json` – the list Custom Module Manager reads, same place and format as before
- `catalog/modules.json` – the same data for the modules page and anyone else
- `catalog/report.md` – warnings and modules without `composer.json`
- `catalog/screenshots/`, `catalog/suggestions/` – copied screenshots, suggested `composer.json` files

[`site/index.html`](site/index.html) is a modules page that shows `catalog/modules.json`.
How it works, and what a module author can put in `composer.json`: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Add a module

Open a pull request with one file `catalog/registry/modules/owner__repo.json`:

```json
{
  "package": "owner/repo",
  "module_name": "_folder-name_",
  "repository": "https://github.com/owner/repo",
  "added": "2026-12-31",
  "install": { "update_service": "GithubModuleUpdate", "repository": "owner/repo", "tag_prefix": "v" }
}
```

Everything else – description, categories, screenshots, compatibility – comes from the
module's `composer.json`.

## Maintain the list

Edit the registry file on `main` instead of `custom_module_list.json` on `config`; the next
run writes the list. Tested compatibility goes into `versions` (`conflict` per version), data
for modules without `composer.json` into `list_data`. The registry was seeded from the list
as it was at the start, so nothing is lost.

## Run it locally

Python 3.10 or later, no packages needed. The build needs the current list from the `config`
branch – without it, modules that have no `composer.json` at their release tag get only the
minimum. Check the branch out next to this folder once (from the repository root):

```sh
git worktree add config config
echo config/ >> .git/info/exclude   # keeps it out of git status
```

Then in this folder:

```sh
python -m unittest discover -s tests -t .     # tests
python -m tools.catalog validate              # check the registry
GITHUB_TOKEN=… python -m tools.catalog build --cmm-file ../config/custom_module_list.json
python -m http.server                         # then open http://localhost:8000/site/?data=../dist/modules.json
```

`--cmm-file` is read and then replaced. `../config/custom_module_list.json` is also the default
when that folder exists; otherwise the build warns and writes the list into `dist/`.

`python -m tools.catalog seed` adds registry files for modules that are new in the list on
the `config` branch (existing files stay as they are).
