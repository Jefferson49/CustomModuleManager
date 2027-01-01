"""Build the module catalog from the registry and the modules' own repositories.

Rules (docs/ARCHITECTURE.md):
- The registry holds what never changes (module name, repository) plus the list
  maintainer's data ("list_data") with its "last_updated".
- Everything else comes from the module's composer.json at its latest release.
  When that file changed in a commit newer than "last_updated", the author's
  values win; otherwise the list maintainer's values win. Gaps are filled from
  the other source, then from defaults.
- A module that can't be read keeps its last good data.
"""

from __future__ import annotations

import datetime as dt
import hashlib
import json
import re
import shutil
import sys
from dataclasses import dataclass, field
from pathlib import Path

from .constraints import ConstraintError, compatible_series, satisfies
from .hosts import Host, RepoFacts, make_host, parse_repository
from .http import FetchError, Http, RateLimited

FIELDS = ("title", "description", "categories", "screenshots", "status", "authors", "license", "homepage")
STATUSES = ("active", "deprecated", "inactive")
MAX_SCREENSHOT_BYTES = 2_000_000
IMAGE_TYPES = {b"\x89PNG\r\n\x1a\n": "png", b"\xff\xd8\xff": "jpg", b"GIF87a": "gif", b"GIF89a": "gif"}
# Key order of Custom Module Manager's list (sortComposerJsonData) - keeps diffs small.
CMM_KEY_ORDER = ("version", "time", "conflict", "name", "description", "extra", "require", "require-dev",
                 "minimum-stability", "prefer-stable", "replace", "authors", "homepage", "readme", "support", "type",
                 "keywords", "license", "repositories", "custom_repositories", "config", "autoload", "autoload-dev",
                 "archive", "scripts", "scripts-descriptions")
QUIET_DAYS, DORMANT_DAYS = 365, 3 * 365


# ---------------------------------------------------------------- registry

def load_config(root: Path) -> dict:
    return json.loads((root / "registry" / "config.json").read_text())


def registry_file(package: str) -> str:
    return package.replace("/", "__") + ".json"


def load_registry(root: Path) -> list[dict]:
    entries = []
    for path in sorted((root / "registry" / "modules").glob("*.json")):
        entries.append(json.loads(path.read_text()))
    return entries


def validate_registry(entries: list[dict], config: dict) -> list[str]:
    """Problems that must be fixed before a registry change is accepted."""
    problems = []
    keys = {c["key"] for c in config["categories"]}
    seen_packages, seen_names = set(), {}
    for entry in entries:
        package = entry.get("package", "?")
        where = f"{package}:"
        for required in ("package", "module_name", "repository"):
            if not isinstance(entry.get(required), str) or not entry.get(required):
                problems.append(f"{where} '{required}' is missing")
        if package in seen_packages:
            problems.append(f"{where} listed twice")
        seen_packages.add(package)
        name = entry.get("module_name")
        if name in seen_names:
            problems.append(f"{where} module name {name} is also used by {seen_names[name]}")
        seen_names[name] = package
        if isinstance(name, str) and not re.fullmatch(r"_[^/\\\s]+_", name):
            problems.append(f"{where} module name must look like _folder_ (got {name!r})")
        try:
            parse_repository(entry.get("repository", ""))
        except ValueError as error:
            problems.append(f"{where} {error}")
        data = entry.get("list_data") or {}
        for category in data.get("categories") or []:
            if category not in keys:
                problems.append(f"{where} unknown category {category!r}")
        if data.get("status") not in (None, *STATUSES):
            problems.append(f"{where} status must be one of {', '.join(STATUSES)}")
        for version in entry.get("versions") or []:
            if version.get("conflict"):
                try:
                    satisfies("2.2.0", version["conflict"])
                except ConstraintError as error:
                    problems.append(f"{where} version {version.get('version')}: {error}")
        if entry.get("last_updated") and not _parse_time(entry["last_updated"]):
            problems.append(f"{where} last_updated is not an ISO date")
    return problems


# ---------------------------------------------------------------- helpers

def _parse_time(text: str | None) -> dt.datetime | None:
    if not text:
        return None
    try:
        value = dt.datetime.fromisoformat(text.replace("Z", "+00:00"))
    except ValueError:
        return None
    return value if value.tzinfo else value.replace(tzinfo=dt.timezone.utc)


def _day(text: str | None) -> str | None:
    value = _parse_time(text)
    return value.date().isoformat() if value else None


def version_from_tag(tag: str, prefix: str | None) -> str:
    if prefix and tag.startswith(prefix):
        return tag[len(prefix):]
    return tag[1:] if re.match(r"^[vV]\d", tag) else tag


def sort_like_cmm(item: dict) -> dict:
    order = {key: index for index, key in enumerate(CMM_KEY_ORDER)}
    return dict(sorted(item.items(), key=lambda kv: (0, order[kv[0]], "") if kv[0] in order else (1, 0, kv[0])))


def versions_max(known) -> str:
    return max(known, key=_version_key)


def keep_rule_changes(versions: list[dict]) -> list[dict]:
    """Newest first; drop a version whose webtrees rule equals the next newer one's.

    As Custom Module Manager's removeEarlierVersionsWithSameConflictRule: the list keeps the
    compatibility of former releases without listing every release.
    """
    kept: list[dict] = []
    for version in versions:
        if kept and (version.get("conflict") or "") == (kept[-1].get("conflict") or ""):
            if _is_alpha_beta(kept[-1]["version"]) and not _is_alpha_beta(version["version"]):
                kept.append(version)
            continue
        kept.append(version)
    return kept


def _is_alpha_beta(version: str) -> bool:
    return re.search(r"(alpha|beta)", version) is not None


def _is_unstable(text: str) -> bool:
    return re.search(r"(alpha|beta|rc|dev)", text, re.I) is not None


def _clean_text(value, limit: int) -> str | None:
    if not isinstance(value, str):
        return None
    value = re.sub(r"\s+", " ", re.sub(r"<[^>]*>", "", value)).strip()
    return value[:limit] or None


def _authors(value) -> list[dict] | None:
    if not isinstance(value, list):
        return None
    authors = []
    for author in value:
        if isinstance(author, dict) and isinstance(author.get("name"), str) and author["name"].strip():
            item = {"name": author["name"].strip()}
            if isinstance(author.get("homepage"), str) and author["homepage"].startswith(("http://", "https://")):
                item["homepage"] = author["homepage"]
            authors.append(item)
    return authors or None


def _license(value) -> str | None:
    if isinstance(value, list):
        value = ", ".join(v for v in value if isinstance(v, str))
    return value.strip() if isinstance(value, str) and value.strip() else None


def author_data(composer: dict) -> dict:
    """The catalog fields an author gives in composer.json (standard fields and extra.webtrees)."""
    extra = composer.get("extra") if isinstance(composer.get("extra"), dict) else {}
    webtrees = extra.get("webtrees") if isinstance(extra.get("webtrees"), dict) else {}
    categories = webtrees.get("categories")
    screenshots = webtrees.get("screenshots")
    homepage = composer.get("homepage")
    return {
        "title": _clean_text(webtrees.get("title"), 100),
        "description": _clean_text(composer.get("description"), 500),
        "categories": [c for c in categories if isinstance(c, str)] if isinstance(categories, list) else None,
        "screenshots": [s for s in screenshots if isinstance(s, str)] if isinstance(screenshots, list) else None,
        "status": webtrees.get("status") if isinstance(webtrees.get("status"), str) else None,
        "authors": _authors(composer.get("authors")),
        "license": _license(composer.get("license")),
        "homepage": homepage if isinstance(homepage, str) and homepage.startswith(("http://", "https://")) else None,
    }


def composer_conflict(composer: dict | None) -> str | None:
    if not composer or not isinstance(composer.get("conflict"), dict):
        return None
    value = composer["conflict"].get("fisharebest/webtrees")
    return value.strip() if isinstance(value, str) and value.strip() else None


def sources_author_first(author_date: str | None, last_updated: str | None) -> bool:
    """Whether the author's composer.json changed after the list maintainer's last edit."""
    author_time, list_time = _parse_time(author_date), _parse_time(last_updated)
    return author_time is not None and (list_time is None or author_time > list_time)


def merge_fields(author: dict | None, author_date: str | None, listed: dict, last_updated: str | None) -> tuple[dict, dict]:
    """The value and its source ("author" / "list") of every field; None when neither gives it."""
    author = author or {}
    author_first = sources_author_first(author_date, last_updated)
    order = (("author", author), ("list", listed)) if author_first else (("list", listed), ("author", author))
    values, sources = {}, {}
    for name in FIELDS:
        values[name], sources[name] = None, None
        for source, data in order:
            value = data.get(name)
            if value not in (None, "", []):
                values[name], sources[name] = value, source
                break
    return values, sources


def clean_categories(values, config: dict, warnings: list[str]) -> list[str]:
    keys = [c["key"] for c in config["categories"]]
    by_cmm = {cmm: c["key"] for c in config["categories"] for cmm in c["cmm"]}
    result = []
    for value in values or []:
        key = value if value in keys else by_cmm.get(value)
        if key is None:
            warnings.append(f"unknown category {value!r}")
        elif key not in result:
            result.append(key)
    if len(result) > config["max_per_module"]:
        warnings.append(f"more than {config['max_per_module']} categories - the first are kept")
    return result[: config["max_per_module"]] or [config["default"]]


def cmm_category(categories: list[str], listed_cmm: str | None, config: dict) -> str:
    """The category Custom Module Manager knows (until it uses the catalog's own)."""
    if listed_cmm:
        return listed_cmm
    for category in config["categories"]:
        if category["key"] == categories[0] and category["cmm"]:
            return category["cmm"][0]
    return "none"


def activity(facts: RepoFacts | None, latest_date: str | None, today: dt.date) -> str:
    if facts and facts.archived:
        return "dormant"
    dates = [d for d in (_parse_time(facts.pushed) if facts else None, _parse_time(latest_date)) if d]
    if not dates:
        return "dormant"
    age = (today - max(dates).date()).days
    return "active" if age <= QUIET_DAYS else "quiet" if age <= DORMANT_DAYS else "dormant"


def image_type(data: bytes) -> str | None:
    for magic, extension in IMAGE_TYPES.items():
        if data.startswith(magic):
            return extension
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "webp"
    return None


# ---------------------------------------------------------------- build

@dataclass
class Result:
    entry: dict
    cmm_versions: list[dict]
    warnings: list[str] = field(default_factory=list)
    failed: bool = False
    suggestion: dict | None = None


class Builder:
    def __init__(self, root: Path, http: Http, *, out: Path, public_url: str, cmm_file: Path | None = None,
                 today: dt.date | None = None, log=lambda message: print(message, file=sys.stderr)):
        self.root, self.http, self.out = root, http, out
        self.cmm_file = cmm_file or out / "custom_module_list.json"
        self.public_url = public_url.rstrip("/") + "/"
        self.today = today or dt.date.today()
        self.config = load_config(root)
        self.log = log
        self.rate_limited: set[str] = set()
        previous = out / "modules.json"
        self.previous = {}
        if previous.exists():
            try:
                self.previous = {m["package"]: m for m in json.loads(previous.read_text())["modules"]}
            except (ValueError, KeyError):
                self.previous = {}
        self.previous_cmm = {}
        if not self.cmm_file.exists():
            self.log(f"warning: {self.cmm_file} not found - modules without composer.json get only the minimum; "
                     "pass --cmm-file with the current custom_module_list.json")
        if self.cmm_file.exists():
            try:
                self.previous_cmm = json.loads(self.cmm_file.read_text())["packages"]
            except (ValueError, KeyError, TypeError):
                self.previous_cmm = {}
        self.new_screenshots: dict[str, bytes] = {}

    # one module ---------------------------------------------------------

    def module(self, entry: dict) -> Result:
        package = entry["package"]
        warnings: list[str] = []
        previous = self.previous.get(package)
        host_name = parse_repository(entry["repository"])[0]
        host = None if host_name in self.rate_limited else make_host(self.http, entry["repository"])
        facts = composer = author_date = None
        latest = None
        ref = None
        failed = False

        if host is None and host_name not in self.rate_limited:
            warnings.append(f"repository host {host_name} is not supported - list data only")
        elif host is not None:
            try:
                facts = host.facts()
                if facts is None:
                    warnings.append("repository not found")
                else:
                    latest, ref = self._latest(entry, facts, warnings)
                    if ref:
                        composer, author_date = self._composer(host, ref, warnings)
            except RateLimited:
                self.rate_limited.add(host_name)
                self.log(f"{host_name}: rate limited - keeping the last data for the remaining modules")
                facts = None
                failed = previous is None
            except FetchError as error:
                warnings.append(f"could not read the repository: {error}")
                failed = True

        if facts is None and previous is not None:
            # Keep the last good data; only the registry's own values may have changed.
            kept = dict(previous)
            kept["warnings"] = warnings + ["data from an earlier run"]
            kept.update(self._registry_fields(entry))
            return Result(kept, self._cmm_from_previous(entry, kept), kept["warnings"], failed)

        listed = dict(entry.get("list_data") or {})
        author = author_data(composer) if composer else None
        values, sources = merge_fields(author, author_date, listed, entry.get("last_updated"))

        categories = clean_categories(values["categories"], self.config, warnings)
        status = values["status"] if values["status"] in STATUSES else "active"
        if values["status"] not in (None, *STATUSES):
            warnings.append(f"unknown status {values['status']!r}")
        title = values["title"] or parse_repository(entry["repository"])[2]
        description = values["description"] or (_clean_text(facts.description, 500) if facts else None) or ""
        screenshots = self._screenshots(package, host, ref, values["screenshots"], sources["screenshots"], previous, warnings)

        versions = self._versions(entry, latest, composer, previous, warnings)
        latest_conflict = versions[0]["conflict"] if versions else None
        is_composer_version = composer is not None and latest is not None and bool(versions) and versions[0]["version"] == latest["version"]
        if versions and (latest is None or not is_composer_version):
            latest = {"version": versions[0]["version"], "tag": None, "date": versions[0].get("date")}
        series = compatible_series(latest_conflict, self.config["webtrees_series"])

        record = {
            "package": package,
            **self._registry_fields(entry),
            "title": title,
            "description": description,
            "categories": categories,
            "screenshots": screenshots,
            "authors": values["authors"] or [],
            "license": values["license"] or (facts.license if facts and facts.license not in (None, "NOASSERTION") else None),
            "homepage": values["homepage"] or entry["repository"],
            "status": status,
            "activity": activity(facts, latest["date"] if latest else None, self.today),
            "archived": bool(facts and facts.archived),
            "latest": latest,
            "versions": versions,
            "webtrees": series,
            "stars": facts.stars if facts else None,
            "downloads": facts.downloads if facts else None,
            "tags": facts.tags if facts else [],
            "pushed": _day(facts.pushed) if facts else None,
            "created": _day(facts.created) if facts else None,
            "has_composer": composer is not None,
            "sources": {k: v for k, v in sources.items() if v},
            "warnings": warnings,
        }
        suggestion = None if composer is not None else self._suggestion(entry, record, latest_conflict)
        # The composer.json describes the newest release; only that version's entry takes it over.
        return Result(record, self._cmm_versions(entry, record, composer if is_composer_version else None), warnings, failed, suggestion)

    def _registry_fields(self, entry: dict) -> dict:
        host, owner, name = parse_repository(entry["repository"])
        return {
            "module_name": entry["module_name"],
            "repository": entry["repository"],
            "host": host,
            "maintainer": entry.get("maintainer"),
            "added": entry.get("added"),
            "last_updated": entry.get("last_updated"),
        }

    def _latest(self, entry: dict, facts: RepoFacts, warnings: list[str]) -> tuple[dict | None, str | None]:
        install = entry.get("install") or {}
        prefix = install.get("tag_prefix")
        if not install.get("no_release"):
            stable = [r for r in facts.releases
                      if not r.is_prerelease and not _is_unstable(r.tag) and re.search(r"\d", version_from_tag(r.tag, prefix))]
            if stable:
                # The newest release: version numbers are not reliable enough (typos like v2.20).
                release = max(stable, key=lambda r: r.date)
                return {"version": version_from_tag(release.tag, prefix), "tag": release.tag, "date": _day(release.date)}, release.tag
            warnings.append("no stable release - read from the default branch")
        branch = install.get("default_branch") or facts.default_branch
        return None, branch

    def _composer(self, host: Host, ref: str, warnings: list[str]) -> tuple[dict | None, str | None]:
        body = host.raw(ref, "composer.json", max_bytes=200_000)
        if body is None:
            return None, None
        try:
            composer = json.loads(body)
        except ValueError:
            warnings.append("composer.json is not valid JSON")
            return None, None
        if not isinstance(composer, dict):
            warnings.append("composer.json is not an object")
            return None, None
        return composer, host.path_date(ref, "composer.json")

    def _screenshots(self, package, host, ref, paths, source, previous, warnings) -> list[str]:
        if not paths:
            return []
        folder = registry_file(package).removesuffix(".json")
        previous_shots = (previous or {}).get("screenshots") or []
        same_ref = previous is not None and ((previous.get("latest") or {}).get("tag") or previous.get("ref")) == ref
        result = []
        for index, path in enumerate(paths[:5], start=1):
            if not isinstance(path, str) or ".." in path.split("/"):
                warnings.append(f"screenshot {path!r} skipped")
                continue
            try:
                if path.startswith(("https://", "http://")):
                    data = self.http.get(path, max_bytes=MAX_SCREENSHOT_BYTES)
                elif host is not None and ref:
                    if same_ref and len(previous_shots) >= index and (self.out / previous_shots[index - 1]).exists():
                        result.append(previous_shots[index - 1])
                        continue
                    data = host.raw(ref, path.lstrip("/"), max_bytes=MAX_SCREENSHOT_BYTES)
                else:
                    data = None
            except FetchError as error:
                warnings.append(f"screenshot {path!r}: {error}")
                continue
            if data is None:
                warnings.append(f"screenshot {path!r} not found")
                continue
            extension = image_type(data)
            if extension is None:
                warnings.append(f"screenshot {path!r} is not a PNG, JPEG, GIF or WebP image")
                continue
            name = f"screenshots/{folder}/{index}-{hashlib.sha1(data).hexdigest()[:8]}.{extension}"
            self.new_screenshots[name] = data
            result.append(name)
        if len(paths) > 5:
            warnings.append("more than 5 screenshots - the first 5 are kept")
        return result

    def _combine(self, author: str, listed: str | None, version: str, warnings: list[str]) -> str:
        """The list's rule for a version stays: it was tested, or already takes the author's rule into account."""
        if not listed:
            return author
        if listed != author:
            warnings.append(f"the author's rule {author!r} for {version} differs from the list's {listed!r} - the list's is kept")
        return listed

    def _versions(self, entry: dict, latest: dict | None, composer: dict | None, previous: dict | None,
                  warnings: list[str]) -> list[dict]:
        """Version history, newest first, each with its conflict rule for webtrees."""
        known: dict[str, dict] = {}
        for version in (previous or {}).get("versions") or []:
            known[version["version"]] = dict(version)
        listed_conflicts = {}
        for version in entry.get("versions") or []:
            item = known.setdefault(version["version"], {"version": version["version"], "date": None, "conflict": None})
            if version.get("time"):
                item["date"] = item["date"] or version["time"]
            if version.get("other_conflicts"):
                item["other_conflicts"] = version["other_conflicts"]
            if "conflict" in version:
                # The list maintainer's word for this version - e.g. found in a test installation.
                # "" says: no conflict known (Custom Module Manager then offers it for every webtrees).
                item["conflict"] = version["conflict"]
                if version["conflict"]:
                    listed_conflicts[version["version"]] = version["conflict"]
        highest = max((_version_key(v) for v in known), default=None)
        if latest and latest["version"] not in known and highest is not None and _version_key(latest["version"]) < highest:
            # E.g. a fix for an older line, or a tag behind the module's own version: the list knows better.
            warnings.append(f"the newest release {latest['version']} is lower than the listed {versions_max(known)} - not added")
            latest = None
        if latest:
            item = known.setdefault(latest["version"], {"version": latest["version"], "date": None, "conflict": None})
            item["date"] = latest["date"] or item["date"]
            author_conflict = composer_conflict(composer)
            author_others = {k: v for k, v in ((composer or {}).get("conflict") or {}).items()
                             if k != "fisharebest/webtrees" and isinstance(v, str)} if isinstance((composer or {}).get("conflict"), dict) else {}
            if author_others:
                item["other_conflicts"] = {**item.get("other_conflicts", {}), **author_others}
            if author_conflict:
                item["conflict"] = self._combine(author_conflict, listed_conflicts.get(latest["version"]), latest["version"], warnings)
        ordered = sorted(known.values(), key=lambda v: (v.get("date") or "", _version_key(v["version"])), reverse=True)
        # A version without a rule takes the rule of the version before it (as Custom Module Manager does).
        for index in range(len(ordered) - 2, -1, -1):
            if ordered[index].get("conflict") is None and ordered[index + 1].get("conflict"):
                ordered[index]["conflict"] = ordered[index + 1]["conflict"]
        return keep_rule_changes(ordered)

    def _suggestion(self, entry: dict, record: dict, conflict: str | None) -> dict:
        suggestion = {
            "name": entry["package"],
            "description": record["description"],
            "type": "webtrees-module",
            "license": record["license"] or "GPL-3.0-or-later",
            "authors": record["authors"] or [{"name": entry["package"].split("/")[0]}],
            "homepage": record["homepage"],
            "extra": {"webtrees": {"title": record["title"], "categories": record["categories"]}},
        }
        if conflict:
            suggestion["conflict"] = {"fisharebest/webtrees": conflict}
        return suggestion

    # Custom Module Manager's format ----------------------------------------

    def _cmm_versions(self, entry: dict, record: dict, composer: dict | None = None) -> list[dict]:
        """Custom Module Manager's entries, newest first.

        The latest version starts from its entry in the last list (or the newest listed entry) and takes
        over what the module's composer.json contains; older versions keep their entry unchanged.
        """
        install = dict(entry.get("install") or {})
        update_service = install.pop("update_service", None) or {"github": "GithubModuleUpdate", "codeberg": "CodebergModuleUpdate"}.get(record["host"], "GithubModuleUpdate")
        params = {
            "repository": install.pop("repository", None) or "/".join(parse_repository(entry["repository"])[1:]),
            **install,
            "category": cmm_category(record["categories"], (entry.get("list_data") or {}).get("cmm_category"), self.config),
            "title": record["title"],
            "description": record["description"],
        }
        manager = {"module_name": entry["module_name"], "update_service": update_service,
                   "params": params, "date_added": entry.get("added") or ""}
        listed_entries = [v for v in self.previous_cmm.get(entry["package"]) or [] if isinstance(v, dict)]
        listed = {v.get("version"): v for v in listed_entries}
        newest_listed = listed_entries[0] if listed_entries else None
        versions = []
        for index, version in enumerate(record["versions"]):
            item = json.loads(json.dumps(listed.get(version["version"], {})))
            if index == 0:
                if not item and newest_listed:
                    # A new release starts from the newest listed entry (disclaimer, authors' roles, ...).
                    item = {k: v for k, v in json.loads(json.dumps(newest_listed)).items() if k not in ("version", "time")}
                # The author's composer.json replaces only what it contains.
                item.update(json.loads(json.dumps(composer or {})))
            item["version"] = version["version"]
            if version.get("date") and not item.get("time"):
                item["time"] = version["date"]
            conflict = item.get("conflict") if isinstance(item.get("conflict"), dict) else {}
            conflict.pop("fisharebest/webtrees", None)
            conflict = ({"fisharebest/webtrees": version["conflict"]} if version.get("conflict") else {}) | conflict
            conflict.update(version.get("other_conflicts") or {})
            if conflict:
                item["conflict"] = conflict
            else:
                item.pop("conflict", None)
            item.setdefault("name", entry["package"])
            if index == 0:
                # The catalog's merged values (author or list maintainer, whoever is newer).
                if record["description"]:
                    item["description"] = record["description"]
                if record["authors"]:
                    item.setdefault("authors", record["authors"])
                item["extra"] = {
                    "custom-module-manager": manager,
                    "catalog": {
                        "categories": record["categories"],
                        "screenshots": [self.public_url + s for s in record["screenshots"]],
                        "status": record["status"], "activity": record["activity"], "archived": record["archived"],
                        "stars": record["stars"], "downloads": record["downloads"], "tags": record.get("tags") or [],
                        "pushed": record["pushed"], "webtrees": record["webtrees"],
                    },
                }
            elif "description" not in item and record["description"]:
                item["description"] = record["description"]
            versions.append(sort_like_cmm(item))
        if not versions:
            versions.append(sort_like_cmm({"version": "not available", "name": entry["package"], "description": record["description"],
                                           "extra": {"custom-module-manager": manager}}))
        return versions

    def _cmm_from_previous(self, entry: dict, record: dict) -> list[dict]:
        return self._cmm_versions(entry, record)

    # all modules -----------------------------------------------------------

    def run(self, *, max_failed_share: float = 0.25) -> int:
        entries = load_registry(self.root)
        problems = validate_registry(entries, self.config)
        if problems:
            for problem in problems:
                self.log("registry: " + problem)
            return 2

        results = []
        for entry in entries:
            try:
                results.append(self.module(entry))
            except Exception as error:  # one broken module must not stop the catalog
                self.log(f"{entry['package']}: {error!r}")
                previous = self.previous.get(entry["package"])
                if previous is None:
                    results.append(Result({"package": entry["package"], **self._registry_fields(entry), "warnings": [f"failed: {error}"]}, [], failed=True))
                else:
                    results.append(Result(previous, self._cmm_from_previous(entry, previous), failed=True))

        failed = sum(1 for r in results if r.failed)
        if entries and failed / len(entries) > max_failed_share:
            self.log(f"{failed} of {len(entries)} modules failed - nothing written")
            return 3

        self.write(results)
        self.log(f"{len(results)} modules, {failed} failed, {self.http.requests} requests")
        return 0

    def write(self, results: list[Result]) -> None:
        out = self.out
        out.mkdir(parents=True, exist_ok=True)
        modules = sorted((r.entry for r in results if "title" in r.entry), key=lambda m: m["package"])
        catalog = {
            "format": 1,
            "categories": [{"key": c["key"], "label": c["label"]} for c in self.config["categories"]],
            "webtrees_series": [s["series"] for s in self.config["webtrees_series"]],
            "modules": modules,
        }
        cmm = {"packages": {r.entry["package"]: r.cmm_versions for r in sorted(results, key=lambda r: r.entry["package"]) if r.cmm_versions}}

        # Screenshots: write the new ones, drop the ones no module uses any more.
        used = {s for m in modules for s in m.get("screenshots", [])}
        for name, data in self.new_screenshots.items():
            path = out / name
            path.parent.mkdir(parents=True, exist_ok=True)
            if not path.exists():
                path.write_bytes(data)
        shots = out / "screenshots"
        if shots.exists():
            for path in sorted(shots.rglob("*"), reverse=True):
                relative = path.relative_to(out).as_posix()
                if path.is_file() and relative not in used:
                    path.unlink()
                elif path.is_dir() and not any(path.iterdir()):
                    path.rmdir()

        suggestions = out / "suggestions"
        if suggestions.exists():
            shutil.rmtree(suggestions)
        missing = [r for r in results if r.suggestion]
        if missing:
            suggestions.mkdir()
            for r in missing:
                (suggestions / ("composer-" + registry_file(r.entry["package"]))).write_text(_dump(r.suggestion))

        _write_if_changed(out / "modules.json", _dump(catalog))
        _write_if_changed(self.cmm_file, _dump_like_php(cmm))
        _write_if_changed(out / "report.md", self.report(results))

    def report(self, results: list[Result]) -> str:
        lines = ["# Catalog report", ""]
        without = sorted(r.entry["package"] for r in results if r.suggestion)
        lines += [f"Modules: {len(results)}. With composer.json: {sum(1 for r in results if r.entry.get('has_composer'))}. "
                  f"Without: {len(without)} (a suggested file for each is in `suggestions/`).", ""]
        noted = [r for r in results if r.warnings]
        if noted:
            lines += ["## Warnings", ""]
            for r in sorted(noted, key=lambda r: r.entry["package"]):
                lines.append(f"- **{r.entry['package']}**: " + "; ".join(r.warnings))
            lines.append("")
        if without:
            lines += ["## Without composer.json", ""] + [f"- {p}" for p in without] + [""]
        return "\n".join(lines)


def _version_key(version: str):
    return [int(p) if p.isdigit() else -1 for p in re.split(r"[.\-]", version)]


def _dump(data) -> str:
    return json.dumps(data, indent=2, ensure_ascii=False) + "\n"


def _dump_like_php(data) -> str:
    # As json_encode(..., JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES): 4 spaces, \\u escapes, no final newline.
    return json.dumps(data, indent=4, ensure_ascii=True)


def _write_if_changed(path: Path, text: str) -> None:
    if not path.exists() or path.read_text() != text:
        path.write_text(text)
