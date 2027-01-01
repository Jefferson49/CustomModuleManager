"""Create registry entries from Custom Module Manager's list - the starting point of the catalog.

Existing registry files are left alone, so this can be run again to pick up
modules that were added to that list in the meantime.
"""

from __future__ import annotations

import json
from pathlib import Path

from .build import load_config, registry_file

# Install details Custom Module Manager needs and the catalog passes on unchanged.
INSTALL_PARAMS = ("repository", "tag_prefix", "no_release", "default_branch", "is_theme", "install_clean",
                  "get_latest_version_from_github", "update_manually")
HOST_URL = {"GithubModuleUpdate": "https://github.com/", "VestaModuleUpdate": "https://github.com/",
            "CodebergModuleUpdate": "https://codeberg.org/"}


def seed(cmm_list: dict, root: Path, *, seeded_at: str) -> list[str]:
    config = load_config(root)
    by_cmm = {cmm: c["key"] for c in config["categories"] for cmm in c["cmm"]}
    folder = root / "registry" / "modules"
    folder.mkdir(parents=True, exist_ok=True)
    created = []
    for package, versions in sorted(cmm_list["packages"].items()):
        path = folder / registry_file(package)
        if path.exists() or not versions:
            continue
        latest = versions[0]
        cmm = latest.get("extra", {}).get("custom-module-manager", {})
        params = cmm.get("params", {})
        service = cmm.get("update_service", "GithubModuleUpdate")
        if service not in HOST_URL or not params.get("repository"):
            continue
        category = params.get("category")
        listed = {
            "title": params.get("title"),
            "description": params.get("description") or latest.get("description"),
            "categories": [by_cmm[category]] if category in by_cmm else [],
            "cmm_category": category,
            "authors": [a for a in latest.get("authors", []) if isinstance(a, dict) and a.get("name")] or None,
        }
        entry = {
            "package": package,
            "module_name": cmm["module_name"],
            "repository": HOST_URL[service] + params["repository"],
            "maintainer": None,
            "added": cmm.get("date_added") or None,
            "install": {"update_service": service, **{k: params[k] for k in INSTALL_PARAMS if k in params}},
            "list_data": {k: v for k, v in listed.items() if v not in (None, [], "")},
            "versions": [_version(v) for v in versions if v.get("version")],
            # No date: until the list maintainer edits the entry, whatever the module gives in its
            # composer.json replaces these starting values.
            "last_updated": None,
        }
        path.write_text(json.dumps(entry, indent=2, ensure_ascii=False) + "\n")
        created.append(package)
    return created


def _version(version: dict) -> dict:
    item = {"version": version["version"]}
    if version.get("time"):
        item["time"] = version["time"]
    # "" keeps Custom Module Manager's meaning: no rule, offered for every webtrees version.
    item["conflict"] = (version.get("conflict") or {}).get("fisharebest/webtrees") or ""
    # Conflicts with other modules, e.g. {"vendor/other-module": "*"}, are kept as they are.
    others = {k: v for k, v in (version.get("conflict") or {}).items() if k != "fisharebest/webtrees"}
    if others:
        item["other_conflicts"] = others
    return item
