"""Composer version constraints - the subset webtrees modules use in "conflict".

A module is compatible with a webtrees version when that version does NOT
satisfy the module's conflict rule for fisharebest/webtrees.
"""

from __future__ import annotations

import re

_STABILITY = {"dev": 0, "alpha": 1, "a": 1, "beta": 2, "b": 2, "rc": 3, "": 4, "stable": 4, "patch": 5, "pl": 5}
_VERSION = re.compile(r"^v?(\d+)(?:\.(\d+|\*|x))?(?:\.(\d+|\*|x))?(?:\.(\d+|\*|x))?(?:[-.]?(dev|alpha|a|beta|b|rc|stable|patch|pl)\.?(\d*))?$", re.I)

Version = tuple  # (major, minor, patch, build, stability, stability_number)


class ConstraintError(ValueError):
    pass


def parse_version(text: str, *, default_stability: str = "") -> tuple[Version, int]:
    """A version and the number of parts given before a wildcard or the end (for ^, ~ and *)."""
    match = _VERSION.match(text.strip())
    if not match:
        raise ConstraintError(f"not a version: {text!r}")
    parts = list(match.group(1, 2, 3, 4))
    given = 0
    numbers = []
    for part in parts:
        if part is None or part.lower() in ("*", "x"):
            break
        numbers.append(int(part))
        given += 1
    numbers += [0] * (4 - len(numbers))
    stability = (match.group(5) or default_stability).lower()
    return (*numbers, _STABILITY[stability], int(match.group(6) or 0)), given


def _bump(version: Version, index: int) -> Version:
    numbers = list(version[:4])
    numbers[index] += 1
    for i in range(index + 1, 4):
        numbers[i] = 0
    return (*numbers, _STABILITY["dev"], 0)


def _atom(text: str):
    """One comparison as a list of (operator, version) that must all hold."""
    text = text.strip()
    if text in ("*", ""):
        return []
    match = re.match(r"^(>=|<=|>|<|!=|==|=|\^|~)?\s*(.+)$", text)
    if not match:
        raise ConstraintError(f"not a constraint: {text!r}")
    op, rest = match.group(1) or "=", match.group(2)
    has_wildcard = bool(re.search(r"\.(\*|x)$", rest, re.I))
    has_stability = bool(re.search(r"(dev|alpha|beta|rc|a|b)\d*$", rest, re.I))

    if op in (">=", "<"):
        # Composer: ">=2.3.0" also matches 2.3.0-dev, "<2.3.0" doesn't.
        version, given = parse_version(rest, default_stability="" if has_stability else "dev")
    else:
        version, given = parse_version(rest)

    if has_wildcard or (op == "=" and given < 3 and not has_stability):
        if given == 0:
            return []
        low = (*version[:4], _STABILITY["dev"], 0)
        return [(">=", low), ("<", _bump(version, given - 1))]
    if op == "^":
        low = (*version[:4], _STABILITY["dev"] if not has_stability else version[4], version[5])
        first_nonzero = next((i for i, n in enumerate(version[:3]) if n != 0), 0)
        index = min(first_nonzero, max(given - 1, 0))
        return [(">=", low), ("<", _bump(version, index))]
    if op == "~":
        low = (*version[:4], _STABILITY["dev"] if not has_stability else version[4], version[5])
        index = max(given - 2, 0)
        return [(">=", low), ("<", _bump(version, index))]
    return [("==" if op == "=" else op, version)]


def _holds(version: Version, op: str, bound: Version) -> bool:
    return {
        ">=": version >= bound, ">": version > bound, "<=": version <= bound,
        "<": version < bound, "==": version == bound, "!=": version != bound,
    }[op]


def satisfies(version_text: str, constraint: str) -> bool:
    """Whether a version satisfies a Composer constraint such as "<2.2 || >=2.3.0"."""
    version, _ = parse_version(version_text)
    constraint = constraint.strip()
    if constraint == "":
        raise ConstraintError("empty constraint")
    for alternative in re.split(r"\s*\|\|?\s*", constraint):
        alternative = re.sub(r"\s+-\s+", " - ", alternative.strip())
        if " - " in alternative:
            low, high = alternative.split(" - ", 1)
            atoms = [(">=", parse_version(low, default_stability="dev")[0]), ("<=", parse_version(high)[0])]
        else:
            atoms = []
            for part in re.split(r"\s*,\s*|\s+(?![<>=!^~]?\s*$)", alternative):
                if part.strip():
                    atoms += _atom(part)
        if all(_holds(version, op, bound) for op, bound in atoms):
            return True
    return False


def compatible_series(conflict: str | None, series: list[dict]) -> list[str] | None:
    """The webtrees series (e.g. "2.2") not in conflict; None when nothing is known."""
    if not conflict:
        return None
    try:
        return [s["series"] for s in series if not satisfies(s["test_version"], conflict)]
    except ConstraintError:
        return None
