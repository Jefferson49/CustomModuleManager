"""Command line: python -m tools.catalog {build,validate,seed}."""

from __future__ import annotations

import argparse
import datetime as dt
import json
import os
import sys
import urllib.request
from pathlib import Path

from .build import Builder, load_config, load_registry, validate_registry
from .http import Http
from .seed import seed

ROOT = Path(__file__).resolve().parents[2]
CONFIG_LIST = ROOT.parent / "config" / "custom_module_list.json"
CMM_LIST = "https://raw.githubusercontent.com/Jefferson49/CustomModuleManager/config/custom_module_list.json"


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="catalog")
    commands = parser.add_subparsers(dest="command", required=True)

    build = commands.add_parser("build", help="read every module's repository and write dist/")
    build.add_argument("--out", type=Path, default=ROOT / "dist")
    build.add_argument("--cmm-file", type=Path, help="Custom Module Manager's current list - read, then replaced "
                       "(default: ../config/custom_module_list.json, the config branch; else in --out)")
    build.add_argument("--cache", type=Path, default=ROOT / ".cache" / "http.json")
    build.add_argument("--public-url", default=os.environ.get("CATALOG_PUBLIC_URL", "dist/"))
    build.add_argument("--max-failed-share", type=float, default=0.25)

    commands.add_parser("validate", help="check the registry files")

    seed_parser = commands.add_parser("seed", help="add registry files for modules in Custom Module Manager's list")
    seed_parser.add_argument("--source", default=CMM_LIST, help="URL or file of custom_module_list.json")

    args = parser.parse_args(argv)

    if args.command == "validate":
        problems = validate_registry(load_registry(ROOT), load_config(ROOT))
        for problem in problems:
            print(problem, file=sys.stderr)
        print(f"{len(load_registry(ROOT))} registry entries, {len(problems)} problems")
        return 1 if problems else 0

    if args.command == "seed":
        if args.source.startswith(("http://", "https://")):
            with urllib.request.urlopen(args.source, timeout=30) as response:
                data = json.loads(response.read())
        else:
            data = json.loads(Path(args.source).read_text())
        created = seed(data, ROOT, seeded_at=dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"))
        print(f"{len(created)} registry entries created")
        return 0

    if args.command == "build" and args.cmm_file is None and CONFIG_LIST.parent.is_dir():
        args.cmm_file = CONFIG_LIST

    http = Http(token=os.environ.get("GITHUB_TOKEN"), cache_file=args.cache)
    try:
        return Builder(ROOT, http, out=args.out, public_url=args.public_url,
                       cmm_file=args.cmm_file).run(max_failed_share=args.max_failed_share)
    finally:
        http.save_cache()


if __name__ == "__main__":
    sys.exit(main())
