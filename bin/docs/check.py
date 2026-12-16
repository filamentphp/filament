"""Check Neo documentation structure and relative references without rendering it."""

import difflib
import html
import pathlib
import posixpath
import re
import sys
import urllib.parse

repository = pathlib.Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else pathlib.Path(__file__).resolve().parents[2]
areas = ("laravel-php", "laravel-rust", "laravel-go", "ui")
implementations = areas[:3]
# Headings that only some implementations have, because of a real language difference:
# page -> heading -> implementations that have it.
language_only_headings = {
    # Go has no enums.
    "02-panels/04-navigation.md": {"Registering navigation groups with an enum": ("laravel-php", "laravel-rust")},
    # Carbon's macro formats are PHP's.
    "05-infolists/02-text-entry.md": {"Date formatting using Carbon macro formats": ("laravel-php",)},
}
# Rust and Go setters take the plain value, and a `without_` method removes a setting.
placeholder_arguments = {
    "rust": re.compile(r"\.\w+\(\s*(?:None\s*\)|Some\()"),
    # `State(nil)` sets an entry's state to null, which is a value.
    "go": re.compile(r"(?:\)\.|^\s+\.?)(?!State\()[A-Z]\w*\(\s*nil\s*\)"),
}
# APIs that Laravel Rust and Laravel Go no longer have, checked in code and prose:
# pattern -> what to write instead.
removed_apis = {
    r"\bLive::|\b(?:forms|filament)(?:::|\.)Live\b(?!\()|[{,]\s*Live\s*[,}]|`Live`": "`Live` was removed; use `live()`, `live_on_blur(true)` and `live_debounce()`, or `LiveOnBlur(true)` and `LiveDebounce()` in Go",
    r"\.(?:live_on_blur|LiveOnBlur)\(\s*\)": "`live_on_blur()` and `LiveOnBlur()` take a value, such as `true`",
}
issues = []
pages = {}
structures = {}
documentation = []
link_pattern = re.compile(r"(?<!!)\[[^\]\n]*\]\((<[^>]+>|[^\s)]+)(?:\s+[\"'][^\n]*?[\"'])?\)")


def page_key(path):
    path = re.sub(r"\.(md|mdx)$", "", posixpath.normpath(urllib.parse.unquote(path)))
    return "/".join(re.sub(r"^\d+[-_\s]+", "", segment) for segment in path.split("/"))


def check_actions(source, relative):
    def report(position, message):
        number = source.count("\n", 0, position) + 1
        issues.append(f"{relative}:{number}: {message}")

    for match in re.finditer(r"\b(?:Actions\\|actions::)(?:\{[^{};]*?\b)?Modal\b|\bactions\.(?:New)?Modal\b", source):
        report(match.start(), "import `Modal` from schemas, not actions")

    # Skip each call's arguments so nested triggers and actions have their own chains.
    stack = []
    ends = {}
    for token in re.finditer(r'''"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\\n])*'|[()]''', source):
        if token[0] == "(":
            stack.append(token.start())
        elif token[0] == ")" and stack:
            ends[stack.pop()] = token.end()

    setter = re.compile(r"\s*(?:->|\.)\s*(\w+)\s*\(")
    for action in re.finditer(r"\b(?:Action(?:Group)?::(?:make|new)|NewAction(?:Group)?)\(|\baction(?:Group|_group)?\b", source):
        group = "group" in action[0].lower()
        position = ends.get(action.end() - 1, action.end())
        while call := setter.match(source, position):
            position = ends.get(call.end() - 1)
            if position is None:
                break
            name = call[1].replace("_", "").lower()
            if name == "badge" and not source[call.end():position - 1].strip():
                continue
            if name in {"tooltip", "size", "outlined", "hiddenlabel", "iconposition", "iconsize", "labeledfrom", "badge", "badgecolor"}:
                report(call.start(1), f"set `{call[1]}()` on the trigger")
            if group and (name.startswith("dropdown") and name != "dropdown" or name in {
                "placement", "autoplacement", "maxheight", "offset", "width", "flip", "teleport", "extradropdownattributes",
            }):
                report(call.start(1), f"set `{call[1]}()` on the dropdown")


def prose(source, relative):
    lines = []
    fence = None
    for line in source.splitlines():
        marker = re.match(r"^\s*(?:> ?)*(?:[-*+] )?(`{3,}|~{3,})(.*)$", line)
        if fence:
            if marker and marker[1][0] == fence[0] and len(marker[1]) >= len(fence) and not marker[2].strip():
                fence = None
            lines.append("")
        elif marker:
            fence = marker[1]
            lines.append("")
        else:
            lines.append(line)
    if fence:
        issues.append(f"{relative}: unclosed code fence")
    return re.sub(r"<!--.*?-->", "", "\n".join(lines), flags=re.S)


for area in areas:
    files = sorted((repository / area / "docs").rglob("*.md"))
    if not files:
        issues.append(f"{area}/docs: no documentation pages found")
    documentation.extend(files)

files = documentation + [
    path
    for area in areas
    for pattern in ("README.md", "*/README.md")
    for path in (repository / area).glob(pattern)
]
for path in files:
    relative = path.relative_to(repository).as_posix()
    source = path.read_text()
    if relative.split("/")[0] in implementations:
        check_actions(source, relative)
    if path in documentation:
        frontmatter = re.match(r"\A---[ \t]*\n(.*?)\n---[ \t]*(?:\n|$)", source, re.S)
        if not frontmatter or not re.search(r"^title:[ \t]*\S", frontmatter[1], re.M):
            issues.append(f"{relative}: missing frontmatter title or closing delimiter")
        else:
            source = source[frontmatter.end():]
    if relative.split("/")[0] in implementations[1:]:
        language = None
        for number, line in enumerate(path.read_text().splitlines(), 1):
            for pattern, replacement in removed_apis.items():
                if re.search(pattern, line):
                    issues.append(f"{relative}:{number}: {replacement}")
            fence = re.match(r"^\s*(`{3,}|~{3,})\s*(\w*)", line)
            if fence:
                language = None if language else fence[2] or "text"
            elif language in placeholder_arguments and placeholder_arguments[language].search(line):
                issues.append(f"{relative}:{number}: pass the setting's value, or remove it with a `without_` method, not `None`, `Some()` or `nil`")
    text = prose(source, relative)
    if path in documentation and relative.split("/")[0] in implementations:
        area, _, page = relative.split("/", 2)
        title = re.search(r"^title:[ \t]*(.*?)\s*$", frontmatter[1], re.M)[1] if frontmatter else ""
        structures.setdefault(page, {})[area] = [(0, title)] + [
            (len(level), heading) for level, heading in re.findall(r"^ {0,3}(#{1,6})\s+(.+?)\s*#*\s*$", text, re.M)
        ]
    anchors = set()
    for heading in re.findall(r"^ {0,3}#{1,6}\s+(.+?)\s*#*\s*$", text, re.M):
        heading = link_pattern.sub(lambda match: re.search(r"\[([^]]*)\]", match[0])[1], heading)
        heading = html.unescape(re.sub(r"<[^>]*>", "", heading)).strip().lower()
        slug = re.sub(r"\s+", "-", re.sub(r"[^\w\s-]", "", heading))
        anchor = slug
        suffix = 1
        while anchor in anchors:
            anchor = f"{slug}-{suffix}"
            suffix += 1
        anchors.add(anchor)

    # Example code must not become links or component configuration to validate.
    text = re.sub(r"(`+).*?\1", "", text, flags=re.S)
    links = [match[1].strip("<>") for match in link_pattern.finditer(text)]
    for component in re.finditer(r"<DynamicSetting\b[^>]*>", text, re.S):
        attributes = re.findall(r"(\w+)\s*=\s*([\"'])(.*?)\2", component[0], re.S)
        settings = {name: value for name, _, value in attributes}
        remainder = re.sub(r"(\w+)\s*=\s*([\"'])(.*?)\2", "", component[0][len("<DynamicSetting"):], flags=re.S)
        if (
            remainder.strip() != "/>"
            or len(settings) != len(attributes)
            or set(settings) != {"language", "methods", "expressions"}
            or settings.get("language") not in {"php", "rust", "go"}
            or settings.get("expressions") not in {"none", "server", "browser"}
            or not re.fullmatch(r"[A-Za-z_]\w*\(\)(?:\s+[A-Za-z_]\w*\(\))*", settings.get("methods", "").strip())
        ):
            issues.append(f"{relative}: invalid DynamicSetting attributes or self-closing tag")
        else:
            # These are the component's documented implicit references.
            links.append("../forms/overview#field-callbacks")
            if settings["expressions"] != "none":
                links.append("../schemas/expressions")
    if text.count("<DynamicSetting") != len(re.findall(r"<DynamicSetting\b[^>]*>", text, re.S)):
        issues.append(f"{relative}: incomplete DynamicSetting tag")
    if re.search(r"<a\b[^>]*\b(?:id|name)\s*=", text, re.I):
        issues.append(f"{relative}: raw HTML alias anchor is unsupported by Markdown export; link to a heading instead")
    key = page_key(relative)
    if key in pages:
        issues.append(f"{relative}: duplicate normalized page path {key}")
    pages[key] = (relative, anchors, links if path in documentation else [])

link_count = 0
for current, (relative, _, links) in pages.items():
    for href in links:
        parsed = urllib.parse.urlsplit(href)
        if parsed.scheme or parsed.netloc or href.startswith("/"):
            continue
        link_count += 1
        target = page_key(posixpath.join(posixpath.dirname(current), parsed.path)) if parsed.path else current
        if target not in pages:
            issues.append(f"{relative}: {href} -> missing page {target}")
        elif parsed.fragment and urllib.parse.unquote(parsed.fragment) not in pages[target][1]:
            issues.append(f"{relative}: {href} -> missing heading anchor")

def outline(headings):
    return [f"{'#' * level or 'title:'} {text}" for level, text in headings]


# Laravel PHP sets each page's structure; Laravel Rust and Laravel Go keep the same pages, titles and headings.
for page, headings in sorted(structures.items()):
    for area in implementations:
        if area not in headings:
            present = ", ".join(other for other in implementations if other in headings)
            issues.append(f"{area}/docs/{page}: missing page that {present} has")
    if "laravel-php" not in headings:
        continue
    allowed = language_only_headings.get(page, {})
    for area in implementations:
        for level, text in headings.get(area, []):
            if text in allowed and area not in allowed[text]:
                issues.append(f"{area}/docs/{page}: heading is allowed only in {', '.join(allowed[text])}: {text}")
    expected = [heading for heading in headings["laravel-php"] if heading[1] not in allowed]
    for area in implementations[1:]:
        actual = [heading for heading in headings.get(area, expected) if heading[1] not in allowed]
        for line in difflib.ndiff(outline(expected), outline(actual)):
            if line[0] in "-+":
                issues.append(f"{area}/docs/{page}: heading {'only in laravel-php' if line[0] == '-' else 'not in laravel-php'}: {line[2:]}")

for issue in issues:
    print(issue, file=sys.stderr)
print(f"{len(documentation)} documentation pages; {link_count} relative references; {len(issues)} issues.")
raise SystemExit(bool(issues))
