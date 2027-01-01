import datetime as dt
import json
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from tools.catalog import build
from tools.catalog.build import Builder, clean_categories, merge_fields, validate_registry
from tools.catalog.constraints import compatible_series, satisfies
from tools.catalog.hosts import Release, RepoFacts, parse_repository
from tools.catalog.http import FetchError

ROOT = Path(__file__).resolve().parents[1]
CONFIG = json.loads((ROOT / "registry" / "config.json").read_text())
PNG = b"\x89PNG\r\n\x1a\n" + b"\0" * 32


class Constraints(unittest.TestCase):
    def test_webtrees_rules(self):
        rule = "<2.2 || >=2.3.0"
        self.assertTrue(satisfies("2.1.99", rule))
        self.assertFalse(satisfies("2.2.99", rule))
        self.assertTrue(satisfies("2.3.0-dev", rule), ">=2.3.0 also covers 2.3.0-dev")
        self.assertFalse(satisfies("2.2.99", "<2.2.3"))
        self.assertTrue(satisfies("2.2.0", "<2.2.3"))
        self.assertTrue(satisfies("2.2.5", "2.2.*"))
        self.assertFalse(satisfies("2.3.0-dev", "2.2.*"))
        self.assertTrue(satisfies("2.9.0", "^2.1"))
        self.assertFalse(satisfies("3.0.0", "^2.1"))
        self.assertTrue(satisfies("2.2.4", "~2.2.1"))
        self.assertFalse(satisfies("2.3.0", "~2.2.1"))
        self.assertTrue(satisfies("2.2.0", ">=2.1, <2.3"))
        self.assertTrue(satisfies("2.2.0", ">=2.1 <2.3"))
        self.assertTrue(satisfies("2.0.5", "<2.1 | >=2.3"))

    def test_compatible_series(self):
        series = CONFIG["webtrees_series"]
        self.assertEqual(compatible_series("<2.2 || >=2.3.0", series), ["2.2"])
        self.assertEqual(compatible_series(">=2.3.0", series), ["2.1", "2.2"])
        self.assertEqual(compatible_series("<2.0.0", series), ["2.1", "2.2", "2.3"])
        self.assertIsNone(compatible_series(None, series))
        self.assertIsNone(compatible_series("nonsense!", series))


class Merging(unittest.TestCase):
    def test_a_newer_composer_json_wins(self):
        values, sources = merge_fields({"title": "Author"}, "2026-12-30T00:00:00Z", {"title": "List", "license": "MIT"}, "2026-12-01T00:00:00Z")
        self.assertEqual(values["title"], "Author")
        self.assertEqual(sources["title"], "author")
        self.assertEqual(values["license"], "MIT", "gaps come from the other source")

    def test_a_newer_list_edit_wins(self):
        values, _ = merge_fields({"title": "Author", "status": "active"}, "2026-11-01T00:00:00Z", {"title": "List", "status": "inactive"}, "2026-12-01T00:00:00Z")
        self.assertEqual(values["title"], "List")
        self.assertEqual(values["status"], "inactive")

    def test_without_a_list_date_the_module_wins(self):
        values, _ = merge_fields({"title": "Author"}, "2020-01-01T00:00:00Z", {"title": "List"}, None)
        self.assertEqual(values["title"], "Author")

    def test_categories(self):
        warnings = []
        self.assertEqual(clean_categories(["frontend_tab", "charts", "fact"], CONFIG, warnings), ["individual", "charts"])
        self.assertEqual(clean_categories([], CONFIG, warnings), ["general"])
        self.assertEqual(clean_categories(["made-up"], CONFIG, warnings), ["general"])
        self.assertIn("unknown category 'made-up'", warnings)
        self.assertEqual(len(clean_categories(["charts", "media", "places", "sources"], CONFIG, warnings)), 3)


class Registry(unittest.TestCase):
    def test_problems(self):
        entry = {"package": "a/b", "module_name": "_b_", "repository": "https://github.com/a/b"}
        self.assertEqual(validate_registry([entry], CONFIG), [])
        problems = validate_registry([entry, dict(entry), {**entry, "package": "c/d", "list_data": {"categories": ["x"]}}], CONFIG)
        self.assertTrue(any("listed twice" in p for p in problems))
        self.assertTrue(any("also used by" in p for p in problems))
        self.assertTrue(any("unknown category" in p for p in problems))
        self.assertTrue(validate_registry([{**entry, "module_name": "b"}], CONFIG))

    def test_repository_urls(self):
        self.assertEqual(parse_repository("https://github.com/Owner/Repo.git"), ("github", "Owner", "Repo"))
        self.assertEqual(parse_repository("https://codeberg.org/o/r"), ("codeberg", "o", "r"))


class FakeHost:
    def __init__(self, files, facts, dates=None, error=None):
        self.files, self._facts, self.dates, self.error = files, facts, dates or {}, error

    def facts(self):
        if self.error:
            raise self.error
        return self._facts

    def raw(self, ref, path, max_bytes=0):
        return self.files.get((ref, path))

    def path_date(self, ref, path):
        return self.dates.get((ref, path))


class Building(unittest.TestCase):
    def setUp(self):
        self.root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.root)
        (self.root / "registry" / "modules").mkdir(parents=True)
        shutil.copy(ROOT / "registry" / "config.json", self.root / "registry" / "config.json")
        self.out = self.root / "dist"
        self.entry = {
            "package": "someone/webtrees-example",
            "module_name": "_webtrees-example_",
            "repository": "https://github.com/someone/webtrees-example",
            "added": "2026-01-01",
            "install": {"update_service": "GithubModuleUpdate", "repository": "someone/webtrees-example", "tag_prefix": "v"},
            "list_data": {"title": "Listed title", "categories": ["charts"], "cmm_category": "charts"},
            "versions": [{"version": "1.0.0", "time": "2026-01-01", "conflict": ">=2.3.0"}],
            "last_updated": "2026-06-01T00:00:00Z",
        }
        self.write_entry(self.entry)

    def write_entry(self, entry):
        (self.root / "registry" / "modules" / build.registry_file(entry["package"])).write_text(json.dumps(entry))

    def builder(self):
        return Builder(self.root, http=mock.Mock(requests=0), out=self.out, public_url="https://example.org/dist/",
                       today=dt.date(2026, 12, 31), log=lambda m: None)

    def facts(self, **changes):
        values = dict(stars=7, pushed="2026-12-01T10:00:00Z", created="2025-01-01T00:00:00Z", default_branch="main",
                      releases=[Release("v1.1.0", "2026-12-01T10:00:00Z", False), Release("v1.2.0-beta", "2026-12-20T00:00:00Z", True)],
                      downloads=42)
        values.update(changes)
        return RepoFacts(**values)

    def run_with(self, host, max_failed_share=0.25):
        with mock.patch.object(build, "make_host", return_value=host):
            code = self.builder().run(max_failed_share=max_failed_share)
        self.assertEqual(code, 0)
        return json.loads((self.out / "modules.json").read_text())["modules"][0], json.loads((self.out / "custom_module_list.json").read_text())

    def test_module_with_composer_json(self):
        composer = {
            "description": "An example module.",
            "authors": [{"name": "Some One"}],
            "license": "GPL-3.0-or-later",
            "conflict": {"fisharebest/webtrees": "<2.2 || >=2.3.0"},
            "extra": {"webtrees": {"title": "Example", "categories": ["media", "nope"], "screenshots": ["docs/shot.png", "docs/missing.png"]}},
        }
        host = FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode(), ("v1.1.0", "docs/shot.png"): PNG},
                        self.facts(), {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"})
        module, cmm = self.run_with(host)

        self.assertEqual(module["title"], "Example", "the composer.json is newer than the list edit")
        self.assertEqual(module["categories"], ["media"])
        self.assertEqual(module["latest"], {"version": "1.1.0", "tag": "v1.1.0", "date": "2026-12-01"})
        self.assertEqual([v["version"] for v in module["versions"]], ["1.1.0", "1.0.0"])
        self.assertEqual(module["versions"][0]["conflict"], "<2.2 || >=2.3.0")
        self.assertEqual(module["webtrees"], ["2.2"])
        self.assertEqual(module["activity"], "active")
        self.assertEqual(len(module["screenshots"]), 1)
        self.assertTrue((self.out / module["screenshots"][0]).read_bytes().startswith(b"\x89PNG"))
        self.assertTrue(any("unknown category" in w for w in module["warnings"]))
        self.assertTrue(any("missing.png" in w for w in module["warnings"]))

        package = cmm["packages"]["someone/webtrees-example"]
        self.assertEqual(package[0]["version"], "1.1.0")
        self.assertEqual(package[0]["conflict"], {"fisharebest/webtrees": "<2.2 || >=2.3.0"})
        self.assertEqual(package[0]["extra"]["custom-module-manager"]["module_name"], "_webtrees-example_")
        self.assertEqual(package[0]["extra"]["custom-module-manager"]["params"]["tag_prefix"], "v")
        self.assertTrue(package[0]["extra"]["catalog"]["screenshots"][0].startswith("https://example.org/dist/screenshots/"))
        self.assertEqual(package[1], {"version": "1.0.0", "time": "2026-01-01", "conflict": {"fisharebest/webtrees": ">=2.3.0"},
                                      "name": "someone/webtrees-example", "description": "An example module."})
        self.assertFalse((self.out / "suggestions").exists())

    def test_module_without_composer_json_keeps_the_list_data_and_gets_a_suggestion(self):
        module, cmm = self.run_with(FakeHost({}, self.facts()))
        self.assertEqual(module["title"], "Listed title")
        self.assertEqual(module["categories"], ["charts"])
        self.assertEqual(module["versions"][0], {"version": "1.1.0", "date": "2026-12-01", "conflict": ">=2.3.0"}, "a new version takes the rule before it")
        suggestion = json.loads((self.out / "suggestions" / "composer-someone__webtrees-example.json").read_text())
        self.assertEqual(suggestion["extra"]["webtrees"]["categories"], ["charts"])
        self.assertIn("Without composer.json", (self.out / "report.md").read_text())

    def test_the_listed_rule_of_a_version_stays(self):
        self.entry["versions"] = [{"version": "1.1.0", "time": "2026-12-01", "conflict": ">=2.3.0"}]
        self.write_entry(self.entry)
        composer = {"conflict": {"fisharebest/webtrees": "<2.1"}}
        module, cmm = self.run_with(FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode()}, self.facts(),
                                             {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"}))
        self.assertEqual(module["versions"][0]["conflict"], ">=2.3.0", "tested, or already combined with the author's rule")
        self.assertEqual(cmm["packages"]["someone/webtrees-example"][0]["conflict"], {"fisharebest/webtrees": ">=2.3.0"})
        self.assertTrue(any("differs from the list's" in w for w in module["warnings"]))

    def test_a_new_release_starts_from_the_newest_listed_entry(self):
        self.out.mkdir()
        listed = {"version": "1.0.0", "time": "2026-01-01", "conflict": {"fisharebest/webtrees": ">=2.3.0"}, "name": "someone/example",
                  "description": "Old", "disclaimer": "Use at your own risk", "authors": [{"name": "Some One", "role": "Developer"}]}
        (self.out / "custom_module_list.json").write_text(json.dumps({"packages": {"someone/webtrees-example": [listed]}}))
        composer = {"description": "New", "license": "GPL-3.0-or-later"}
        _, cmm = self.run_with(FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode()}, self.facts(),
                                        {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"}))
        newest = cmm["packages"]["someone/webtrees-example"][0]
        self.assertEqual((newest["version"], newest["time"]), ("1.1.0", "2026-12-01"))
        self.assertEqual(newest["disclaimer"], "Use at your own risk")
        self.assertEqual(newest["authors"], [{"name": "Some One", "role": "Developer"}])
        self.assertEqual((newest["description"], newest["license"]), ("New", "GPL-3.0-or-later"))

    def test_an_empty_rule_is_not_copied_over(self):
        self.entry["versions"] = [{"version": "1.0.0", "time": "2026-01-01", "conflict": ">=2.3.0"},
                                  {"version": "1.1.0", "time": "2026-12-01", "conflict": ""}]
        self.write_entry(self.entry)
        module, cmm = self.run_with(FakeHost({}, self.facts()))
        self.assertEqual(module["versions"][0]["conflict"], "")
        self.assertNotIn("conflict", cmm["packages"]["someone/webtrees-example"][0])

    def test_tags_that_are_no_version_are_skipped(self):
        module, _ = self.run_with(FakeHost({}, self.facts(releases=[Release("latest", "2026-12-30T00:00:00Z", False), Release("v1.1.0", "2026-12-01T00:00:00Z", False)])))
        self.assertEqual(module["latest"]["version"], "1.1.0")

    def test_the_composer_json_goes_into_the_list_in_cmm_order(self):
        composer = {"autoload": {"psr-4": {"Someone\\": ""}}, "name": "someone/example", "require-dev": {"fisharebest/webtrees": "^2.2"},
                    "description": "Grüße", "conflict": {"fisharebest/webtrees": ">=2.3.0"}}
        self.run_with(FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode()}, self.facts(),
                               {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"}))
        text = (self.out / "custom_module_list.json").read_text()
        latest = json.loads(text)["packages"]["someone/webtrees-example"][0]
        self.assertEqual(list(latest)[:6], ["version", "time", "conflict", "name", "description", "extra"])
        self.assertEqual(latest["name"], "someone/example")
        self.assertEqual(latest["autoload"], {"psr-4": {"Someone\\": ""}})
        self.assertIn('\n    "packages": {', text, "4 spaces, as Custom Module Manager writes it")
        self.assertIn("Gr\\u00fc\\u00dfe", text)
        self.assertFalse(text.endswith("\n"))

    def test_older_versions_keep_their_entry_and_same_rules_are_dropped(self):
        self.entry["versions"] = [{"version": "1.0.0", "time": "2026-01-01", "conflict": ">=2.3.0"},
                                  {"version": "0.9.0", "time": "2025-06-01", "conflict": ">=2.3.0"},
                                  {"version": "0.8.0", "time": "2025-01-01", "conflict": ">=2.2.0"}]
        self.write_entry(self.entry)
        self.out.mkdir()
        listed = {"packages": {"someone/webtrees-example": [
            {"version": "1.0.0", "time": "2026-01-01", "conflict": {"fisharebest/webtrees": ">=2.3.0"}, "name": "someone/example",
             "description": "Old", "autoload": {"psr-4": {}}}]}}
        (self.out / "custom_module_list.json").write_text(json.dumps(listed))
        module, cmm = self.run_with(FakeHost({}, self.facts()))
        self.assertEqual([v["version"] for v in module["versions"]], ["1.1.0", "0.8.0"], "1.0.0 and 0.9.0 share the rule of 1.1.0")

        composer = {"conflict": {"fisharebest/webtrees": "<2.1"}}
        module, cmm = self.run_with(FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode()}, self.facts(),
                                             {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"}))
        self.assertEqual([v["version"] for v in module["versions"]], ["1.1.0", "1.0.0", "0.8.0"], "the rule changed after 1.0.0")

    def test_an_old_entry_is_kept_as_it_is(self):
        self.entry["versions"] = [{"version": "1.0.0", "time": "2026-01-01", "conflict": "<2.2"}]
        self.write_entry(self.entry)
        self.out.mkdir()
        old = {"version": "1.0.0", "time": "2026-01-01", "conflict": {"fisharebest/webtrees": "<2.2"}, "name": "someone/example",
               "description": "Old", "autoload": {"psr-4": {}}}
        (self.out / "custom_module_list.json").write_text(json.dumps({"packages": {"someone/webtrees-example": [old]}}))
        composer = {"conflict": {"fisharebest/webtrees": ">=2.3.0"}}
        _, cmm = self.run_with(FakeHost({("v1.1.0", "composer.json"): json.dumps(composer).encode()}, self.facts(),
                                        {("v1.1.0", "composer.json"): "2026-12-01T09:00:00Z"}))
        self.assertEqual(cmm["packages"]["someone/webtrees-example"][1], old)

    def test_a_release_below_the_listed_version_is_not_added(self):
        self.entry["versions"] = [{"version": "1.5.0", "time": "2026-01-01", "conflict": ">=2.3.0"}]
        self.write_entry(self.entry)
        module, cmm = self.run_with(FakeHost({}, self.facts()))
        self.assertEqual([v["version"] for v in module["versions"]], ["1.5.0"])
        self.assertEqual(module["latest"]["version"], "1.5.0")
        self.assertTrue(any("lower than the listed 1.5.0" in w for w in module["warnings"]))

    def test_conflicts_with_other_modules_stay(self):
        self.entry["versions"] = [{"version": "1.1.0", "time": "2026-12-01", "conflict": ">=2.3.0",
                                   "other_conflicts": {"someone/other-module": "*"}}]
        self.write_entry(self.entry)
        _, cmm = self.run_with(FakeHost({}, self.facts()))
        self.assertEqual(cmm["packages"]["someone/webtrees-example"][0]["conflict"],
                         {"fisharebest/webtrees": ">=2.3.0", "someone/other-module": "*"})

    def test_an_archived_repository_is_dormant(self):
        module, _ = self.run_with(FakeHost({}, self.facts(archived=True)))
        self.assertEqual(module["activity"], "dormant")
        self.assertTrue(module["archived"])

    def test_a_failing_repository_keeps_the_last_data(self):
        self.run_with(FakeHost({}, self.facts()))
        # One module of one failing is above any share - allow it here to see what is kept.
        module, _ = self.run_with(FakeHost({}, None, error=FetchError("timeout")), max_failed_share=1)
        self.assertEqual(module["latest"]["version"], "1.1.0")
        self.assertIn("data from an earlier run", module["warnings"])

    def test_too_many_failures_write_nothing(self):
        with mock.patch.object(build, "make_host", return_value=FakeHost({}, None, error=FetchError("down"))):
            code = self.builder().run()
        self.assertEqual(code, 3)
        self.assertFalse((self.out / "modules.json").exists())


if __name__ == "__main__":
    unittest.main()
