"""What the catalog reads from a module's repository - GitHub and Codeberg (Gitea/Forgejo)."""

from __future__ import annotations

import urllib.parse
from dataclasses import dataclass, field

from .http import Http


@dataclass
class Release:
    tag: str
    date: str          # ISO 8601, published_at
    is_prerelease: bool
    downloads: int = 0


def _releases(items: list) -> list[Release]:
    """Published releases, newest first."""
    published = [r for r in items if isinstance(r, dict) and not r.get("draft") and r.get("tag_name")]
    releases = [Release(r["tag_name"], r.get("published_at") or r.get("created_at") or "", bool(r.get("prerelease")),
                        sum(a.get("download_count", 0) for a in r.get("assets") or [])) for r in published]
    return sorted(releases, key=lambda r: r.date, reverse=True)


def _downloads(releases: list[Release]) -> int | None:
    # As Custom Module Manager estimates it: the most downloads of the last 3 releases.
    return max(r.downloads for r in releases[:3]) if releases else None


@dataclass
class RepoFacts:
    stars: int | None = None
    archived: bool = False
    pushed: str | None = None
    created: str | None = None
    default_branch: str | None = None
    description: str | None = None
    license: str | None = None
    releases: list[Release] = field(default_factory=list)
    downloads: int | None = None

    @property
    def tags(self) -> list[str]:
        """The last 10 release tags - the versions Custom Module Manager offers to install."""
        return [r.tag for r in self.releases[:10]]


def parse_repository(url: str) -> tuple[str, str, str]:
    """(host, owner, name) of a repository URL; host is "github", "codeberg" or the domain."""
    parsed = urllib.parse.urlparse(url if "://" in url else "https://github.com/" + url)
    parts = [p for p in parsed.path.split("/") if p]
    if len(parts) < 2:
        raise ValueError(f"not a repository URL: {url!r}")
    owner, name = parts[0], parts[1].removesuffix(".git")
    domain = parsed.netloc.lower().removeprefix("www.")
    host = {"github.com": "github", "codeberg.org": "codeberg"}.get(domain, domain)
    return host, owner, name


class Host:
    def __init__(self, http: Http, owner: str, name: str):
        self.http, self.owner, self.name = http, owner, name

    def facts(self) -> RepoFacts | None: ...
    def raw(self, ref: str, path: str, max_bytes: int = 5_000_000) -> bytes | None: ...
    def path_date(self, ref: str, path: str) -> str | None: ...


class GitHub(Host):
    api = "https://api.github.com"

    def facts(self) -> RepoFacts | None:
        repo = self.http.json(f"{self.api}/repos/{self.owner}/{self.name}")
        if repo is None:
            return None
        releases = _releases(self.http.json(f"{self.api}/repos/{self.owner}/{self.name}/releases?per_page=100") or [])
        return RepoFacts(
            stars=repo.get("stargazers_count"),
            archived=bool(repo.get("archived")),
            pushed=repo.get("pushed_at"),
            created=repo.get("created_at"),
            default_branch=repo.get("default_branch"),
            description=repo.get("description"),
            license=(repo.get("license") or {}).get("spdx_id") if repo.get("license") else None,
            releases=releases,
            downloads=_downloads(releases),
        )

    def raw(self, ref: str, path: str, max_bytes: int = 5_000_000) -> bytes | None:
        quoted = "/".join(urllib.parse.quote(p) for p in path.split("/"))
        return self.http.get(f"https://raw.githubusercontent.com/{self.owner}/{self.name}/{urllib.parse.quote(ref)}/{quoted}", max_bytes=max_bytes)

    def path_date(self, ref: str, path: str) -> str | None:
        commits = self.http.json(
            f"{self.api}/repos/{self.owner}/{self.name}/commits?path={urllib.parse.quote(path)}&sha={urllib.parse.quote(ref)}&per_page=1")
        if not commits:
            return None
        return commits[0].get("commit", {}).get("committer", {}).get("date")


class Codeberg(Host):
    api = "https://codeberg.org/api/v1"

    def facts(self) -> RepoFacts | None:
        repo = self.http.json(f"{self.api}/repos/{self.owner}/{self.name}")
        if repo is None:
            return None
        releases = _releases(self.http.json(f"{self.api}/repos/{self.owner}/{self.name}/releases?limit=50") or [])
        return RepoFacts(
            stars=repo.get("stars_count"),
            archived=bool(repo.get("archived")),
            pushed=repo.get("updated_at"),
            created=repo.get("created_at"),
            default_branch=repo.get("default_branch"),
            description=repo.get("description"),
            releases=releases,
            downloads=_downloads(releases),
        )

    def raw(self, ref: str, path: str, max_bytes: int = 5_000_000) -> bytes | None:
        quoted = "/".join(urllib.parse.quote(p) for p in path.split("/"))
        return self.http.get(f"https://codeberg.org/{self.owner}/{self.name}/raw/{urllib.parse.quote(ref)}/{quoted}", max_bytes=max_bytes)

    def path_date(self, ref: str, path: str) -> str | None:
        commits = self.http.json(
            f"{self.api}/repos/{self.owner}/{self.name}/commits?path={urllib.parse.quote(path)}&sha={urllib.parse.quote(ref)}&limit=1&stat=false")
        if not commits:
            return None
        return commits[0].get("commit", {}).get("committer", {}).get("date") or commits[0].get("created")


def make_host(http: Http, repository: str) -> Host | None:
    host, owner, name = parse_repository(repository)
    return {"github": GitHub, "codeberg": Codeberg}.get(host, lambda *a: None)(http, owner, name)
