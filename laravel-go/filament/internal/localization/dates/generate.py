"""Generate missing Go date catalogues for bin/sync-neo-translations.php from Unicode CLDR."""

import hashlib
import io
import json
import sys
import tarfile
import urllib.request
from pathlib import Path

# Match the CLDR release used by Laravel Go's plural rules.
version = "48.0.0"
output = Path(__file__).resolve().parent


def archive(package, digest):
    url = f"https://registry.npmjs.org/{package}/-/{package}-{version}.tgz"
    with urllib.request.urlopen(url, timeout=60) as response:
        data = response.read()
    if hashlib.sha256(data).hexdigest() != digest:
        raise ValueError(f"Unexpected checksum for {url}")
    return tarfile.open(fileobj=io.BytesIO(data), mode="r|gz")


def catalogue(dates, root):
    lines = {}
    calendar = dates["calendars"]["gregorian"]
    for group, context in [("months", "format"), ("months", "stand-alone"), ("days", "format")]:
        form = "standalone_" if context == "stand-alone" else ""
        names = calendar[group][context]
        placeholders = root[group][context]
        for width, prefix in [("wide", ""), ("abbreviated", "short_")]:
            for index, name in names[width].items():
                # An abbreviation can match a root placeholder even when the full name is translated.
                if name == placeholders[width][index] and names["wide"][index] == placeholders["wide"][index]:
                    continue
                lines[f"filament::dates.{form}{prefix}{group}.{index}"] = name
    for period in ["am", "pm"]:
        lines[f"filament::dates.periods.{period}"] = calendar["dayPeriods"]["format"]["abbreviated"][period]
    for unit in ["year", "month", "week", "day", "hour", "minute", "second"]:
        for direction in ["past", "future"]:
            patterns = dates["fields"][unit][f"relativeTime-type-{direction}"]
            # Root patterns like '-{0} d' aren't translations. Leave them to Laravel's fallback.
            if patterns["relativeTimePattern-count-other"].startswith(("-{0}", "+{0}")):
                continue
            lines[f"filament::dates.{direction}.{unit}"] = {
                key.removeprefix("relativeTimePattern-count-"): value
                for key, value in patterns.items()
            }
    return lines


with archive("cldr-core", "3b739a175e47e50905050a34612584fd5590c9352b11f36e3498eacff1c9aa94") as core:
    for entry in core:
        if entry.name == "package/supplemental/likelySubtags.json":
            subtags = json.load(core.extractfile(entry))["supplemental"]["likelySubtags"]
            likely = {key.lower(): value.lower() for key, value in subtags.items()}
            break

# CLDR omits default regions (pt_BR → pt) and sometimes includes the script (zh_TW → zh-Hant).
candidates = {}
for locale in sys.argv[1:]:
    tag = locale.replace("_", "-").lower()
    language, _, region = tag.partition("-")
    expanded = likely.get(tag, tag)
    if tag not in likely and language in likely and len(region) in (2, 3):
        # Keep the requested region even when only the language has a likely script.
        expanded = likely[language].rsplit("-", 1)[0] + "-" + region
    candidates[locale] = [tag, expanded, expanded.rsplit("-", 1)[0], language]

wanted = {tag for tags in candidates.values() for tag in tags} | {"und"}
dates = {}
with archive("cldr-dates-full", "72fece9f1c86dc2a5e5ae71fdece65f0dc9907ce4371453b3033cb6ed0c2438b") as data:
    for entry in data:
        if entry.name == "package/LICENSE":
            (output / "LICENSE").write_bytes(data.extractfile(entry).read())
        if not entry.name.endswith(("/ca-gregorian.json", "/dateFields.json")):
            continue
        tag = entry.name.split("/")[-2]
        if tag.lower() in wanted:
            dates.setdefault(tag.lower(), {}).update(json.load(data.extractfile(entry))["main"][tag]["dates"])

for locale, tags in candidates.items():
    source = next((dates[tag] for tag in tags if tag in dates), None)
    # An empty catalogue lets Laravel fall back when CLDR doesn't cover a language.
    lines = catalogue(source, dates["und"]["calendars"]["gregorian"]) if source else {}
    path = output / f"{locale}.json"
    path.write_text(json.dumps(lines, ensure_ascii=False, indent=2, sort_keys=True) + "\n")
