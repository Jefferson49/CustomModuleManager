"""HTTP with retries, conditional requests and rate-limit handling - stdlib only."""

from __future__ import annotations

import json
import time
import urllib.error
import urllib.request
from pathlib import Path

USER_AGENT = "webtrees-module-catalog"


class RateLimited(RuntimeError):
    """The host refuses further requests for now - stop asking it in this run."""


class FetchError(RuntimeError):
    pass


class Http:
    def __init__(self, *, token: str | None = None, cache_file: Path | None = None,
                 timeout: float = 20, retries: int = 3, sleep=time.sleep):
        self.token = token
        self.timeout = timeout
        self.retries = retries
        self.sleep = sleep
        self.cache_file = cache_file
        self.cache: dict[str, dict] = {}
        self.requests = 0
        if cache_file and cache_file.exists():
            try:
                self.cache = json.loads(cache_file.read_text())
            except ValueError:
                self.cache = {}

    def save_cache(self) -> None:
        if self.cache_file:
            self.cache_file.parent.mkdir(parents=True, exist_ok=True)
            self.cache_file.write_text(json.dumps(self.cache))

    def get(self, url: str, *, api: bool = False, max_bytes: int = 5_000_000) -> bytes | None:
        """The body, or None for 404/410. Raises RateLimited or FetchError."""
        headers = {"User-Agent": USER_AGENT}
        if api:
            headers["Accept"] = "application/vnd.github+json"
            if self.token and "api.github.com" in url:
                headers["Authorization"] = f"Bearer {self.token}"
        cached = self.cache.get(url) if api else None
        if cached and cached.get("etag"):
            headers["If-None-Match"] = cached["etag"]

        delay = 2.0
        for attempt in range(self.retries + 1):
            self.requests += 1
            request = urllib.request.Request(url, headers=headers)
            try:
                with urllib.request.urlopen(request, timeout=self.timeout) as response:
                    body = response.read(max_bytes + 1)
                    if len(body) > max_bytes:
                        raise FetchError(f"{url}: larger than {max_bytes} bytes")
                    if api and response.headers.get("ETag"):
                        self.cache[url] = {"etag": response.headers["ETag"], "body": body.decode("utf-8", "replace")}
                    return body
            except urllib.error.HTTPError as error:
                if error.code == 304 and cached:
                    return cached["body"].encode()
                if error.code in (404, 410, 451):
                    return None
                if error.code in (403, 429) and _is_rate_limit(error):
                    raise RateLimited(f"{url}: rate limit") from error
                if error.code < 500 and error.code != 429:
                    raise FetchError(f"{url}: HTTP {error.code}") from error
                last = f"HTTP {error.code}"
            except (urllib.error.URLError, TimeoutError, ConnectionError) as error:
                last = str(error)
            if attempt < self.retries:
                self.sleep(delay)
                delay *= 2
        raise FetchError(f"{url}: {last}")

    def json(self, url: str):
        body = self.get(url, api=True)
        if body is None:
            return None
        try:
            return json.loads(body)
        except ValueError as error:
            raise FetchError(f"{url}: not JSON") from error


def _is_rate_limit(error: urllib.error.HTTPError) -> bool:
    remaining = error.headers.get("X-RateLimit-Remaining") if error.headers else None
    return error.code == 429 or remaining == "0" or (error.headers or {}).get("Retry-After") is not None
