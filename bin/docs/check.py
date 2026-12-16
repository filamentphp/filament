"""Check Neo documentation structure and relative references without rendering it."""

import html
import pathlib
import posixpath
import re
import sys
import urllib.parse

repository = pathlib.Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else pathlib.Path(__file__).resolve().parents[2]
areas = ("laravel-php", "laravel-rust", "laravel-go", "ui")
implementations = areas[:3]
issues = []
pages = {}
backend_pages = {}
documentation = []
link_pattern = re.compile(r"(?<!!)\[[^\]\n]*\]\((<[^>]+>|[^\s)]+)(?:\s+[\"'][^\n]*?[\"'])?\)")


def page_key(path):
    path = re.sub(r"\.(md|mdx)$", "", posixpath.normpath(urllib.parse.unquote(path)))
    return "/".join(re.sub(r"^\d+[-_\s]+", "", segment) for segment in path.split("/"))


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
    if area in implementations:
        for path in files:
            page = path.relative_to(repository / area / "docs").as_posix()
            backend_pages.setdefault(page, []).append(area)

files = documentation + [
    path
    for area in areas
    for pattern in ("README.md", "*/README.md")
    for path in (repository / area).glob(pattern)
]
for path in files:
    relative = path.relative_to(repository).as_posix()
    area = relative.split("/", 1)[0]
    language = area.removeprefix("laravel-") if area in implementations else None
    source = path.read_text()
    if path in documentation:
        frontmatter = re.match(r"\A---[ \t]*\n(.*?)\n---[ \t]*(?:\n|$)", source, re.S)
        if not frontmatter or not re.search(r"^title:[ \t]*\S", frontmatter[1], re.M):
            issues.append(f"{relative}: missing frontmatter title or closing delimiter")
        else:
            source = source[frontmatter.end():]
    text = prose(source, relative)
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
        elif language and settings["language"] != language:
            issues.append(f'{relative}: DynamicSetting requires language="{language}"')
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

for page, present in sorted(backend_pages.items()):
    for area in implementations:
        if area not in present:
            issues.append(f"{area}/docs/{page}: missing page that {', '.join(present)} has")

for issue in issues:
    print(issue, file=sys.stderr)
print(f"{len(documentation)} documentation pages; {link_count} relative references; {len(issues)} issues.")
raise SystemExit(bool(issues))
