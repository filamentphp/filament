use std::borrow::Cow;
use std::cell::{Cell, Ref, RefCell};
use std::collections::HashMap;
use std::fmt::Write as _;

use ego_tree::{NodeId, NodeRef, Tree};
use html5ever::tendril::{StrTendril, TendrilSink};
use html5ever::tree_builder::{ElementFlags, NodeOrText, QuirksMode, Tracer, TreeSink};
use html5ever::{Attribute, ParseOpts, QualName, local_name, ns, parse_fragment};
use laravel_core::html::escape_into;
use serde_json::{Map, Value, json};

use super::renderer::{BLOCKS, MARKS, TRIM_CHARACTERS};
use super::{RichContent, TipTapExtension, color, plugin};

// HTML adds wrappers such as `tbody` and inline marks that don't count toward document depth.
const MAX_HTML_DEPTH: usize = 150;

struct OpenHandles(Cell<usize>);

impl Tracer for OpenHandles {
    type Handle = NodeId;

    fn trace_handle(&self, _: &NodeId) {
        self.0.set(self.0.get() + 1);
    }
}

fn tree(markup: &str) -> Option<Tree<Node>> {
    let mut parser = parse_fragment(
        Document {
            tree: RefCell::new(Tree::new(Node::Ignored)),
            elements: Cell::new(0),
            attribute_bytes: Cell::new(markup.len().saturating_mul(10).max(1_000_000)),
        },
        ParseOpts::default(),
        QualName::new(None, ns!(html), local_name!("body")),
        Vec::new(),
        false,
    );

    // Limit both open elements and marks the HTML parser reopens in later paragraphs.
    let mut remaining = markup;
    let mut tags = 0;
    while !remaining.is_empty() {
        let (chunk, rest) = remaining.split_at(remaining.floor_char_boundary(1024));
        tags += remaining
            .as_bytes()
            .windows(2)
            .take(chunk.len())
            .filter(|pair| pair[0] == b'<' && pair[1].is_ascii_alphabetic())
            .count();
        parser.process(chunk.into());
        let handles = OpenHandles(Cell::new(0));
        parser.tokenizer.sink.trace_handles(&handles);
        if handles.0.get() > 512
            || parser.tokenizer.sink.sink.elements.get() > 4 * tags + 1000
            || parser.tokenizer.sink.sink.attribute_bytes.get() == 0
        {
            return None;
        }
        remaining = rest;
    }
    Some(parser.finish())
}

pub(super) fn parse(markup: &str, extensions: &[TipTapExtension]) -> Option<Value> {
    let tree = tree(markup)?;
    let mut bytes = markup.len().saturating_mul(10).max(1_000_000);
    let mut document = json!({"type":"doc"});
    document["content"] = Value::Array(children(
        tree.root().first_child()?,
        &mut Vec::new(),
        0,
        &mut bytes,
        extensions,
    ));
    Some(document)
}

#[expect(
    clippy::too_many_lines,
    reason = "HTML import walks blocks and inline marks together under the same expansion budget"
)]
fn children(
    parent: NodeRef<'_, Node>,
    marks: &mut Vec<(Value, usize)>,
    depth: usize,
    bytes: &mut usize,
    extensions: &[TipTapExtension],
) -> Vec<Value> {
    let mut nodes = Vec::new();
    if depth >= MAX_HTML_DEPTH {
        return nodes;
    }

    for child in parent.children() {
        let element = match child.value() {
            Node::Text(text) => {
                let text = text.replace(['\t', '\r', '\n'], " ");
                nodes.push(inline(json!({"type":"text", "text":text}), marks, bytes));
                continue;
            }
            Node::Ignored => continue,
            Node::Element(element) => element,
        };
        let attributes = &element.attributes;
        let class = |name: &str| {
            attributes["class"]
                .as_str()
                .is_some_and(|classes| classes.split_ascii_whitespace().any(|value| value == name))
        };
        let local: &str = &element.name.local;
        let tag = match local {
            "script" | "style" | "template" | "noscript" | "svg" | "math" => continue,
            "div" if attributes["data-type"] == "renderedCustomBlock" => continue,
            "div" if attributes["data-type"] == "customBlock" => {
                let mut node = json!({"type":"customBlock", "attrs":{"id":attributes["data-id"]}});
                node["attrs"]["config"] = attributes["data-config"]
                    .as_str()
                    .and_then(|value| serde_json::from_str(value).ok())
                    .unwrap_or_default();
                nodes.push(node);
                continue;
            }
            "span" | "a" if attributes["data-type"] == "mention" => {
                let trigger = attributes["data-char"].as_str().unwrap_or("@");
                let mention =
                    json!({"type":"mention","attrs":{"id":attributes["data-id"],"char":trigger}});
                nodes.push(inline(mention, marks, bytes));
                continue;
            }
            "span" if attributes["data-type"] == "mergeTag" => {
                let tag = json!({"type":"mergeTag","attrs":{"id":attributes["data-id"]}});
                nodes.push(inline(tag, marks, bytes));
                continue;
            }
            "img" => {
                let image = json!({"type": "image", "attrs": {
                    "id": attributes["data-id"], "alt": attributes["alt"],
                    "width": attributes["width"].as_str().and_then(integer),
                }});
                nodes.push(inline(image, marks, bytes));
                continue;
            }
            "br" => {
                nodes.push(inline(json!({"type":"hardBreak"}), marks, bytes));
                continue;
            }
            "b" => "strong",
            "i" => "em",
            "del" | "strike" => "s",
            "span" if class("color") => "span.color",
            "div" if class("grid-layout") => "div.grid-layout",
            "div" if class("grid-layout-col") => "div.grid-layout-col",
            "div" if class("lead") => "div.lead",
            "div" if attributes["data-type"] == "detailsContent" => "div.detailsContent",
            "div"
                if !child
                    .descendants()
                    .skip(1)
                    .any(|node| node.value().is_block()) =>
            {
                "p"
            }
            tag => tag,
        };

        let plugin = extensions.iter().find_map(|extension| {
            if local != extension.tag {
                return None;
            }
            let mut node = json!({"type":extension.name});
            if let Some(parse) = &extension.parse {
                extension
                    .copy_attributes(&Value::Object(parse(attributes.as_object()?)?), &mut node);
            } else {
                extension.copy_attributes(attributes, &mut node);
            }
            Some((node, extension.mark))
        });
        let (mut node, is_mark) = if let Some(plugin) = plugin {
            plugin
        } else if let Some(&(kind, _)) = MARKS.iter().find(|&&(_, name)| tag == name) {
            let mut mark = json!({"type":kind});
            if kind == "link" {
                mark["attrs"] = json!({"href":attributes["href"],"target":attributes["target"]});
            } else if kind == "textColor" {
                mark["attrs"]["data-color"] = attributes["data-color"].clone();
            }
            (mark, true)
        } else {
            (
                match tag {
                    "h1" | "h2" | "h3" | "h4" | "h5" | "h6" => {
                        json!({"type":"heading", "attrs":{"level":tag.as_bytes()[1] - b'0'}})
                    }
                    "ol" => {
                        let start = attributes["start"]
                            .as_str()
                            .and_then(|value| {
                                value.trim_matches(TRIM_CHARACTERS).parse::<i64>().ok()
                            })
                            .unwrap_or(1);
                        json!({"type":"orderedList", "attrs":{"start":start}})
                    }
                    "pre" => {
                        let text: String = child
                            .descendants()
                            .filter_map(|node| match node.value() {
                                Node::Text(text) => Some(text.as_ref()),
                                _ => None,
                            })
                            .collect();
                        nodes.push(
                            json!({"type":"codeBlock", "content":[{"type":"text", "text":text}]}),
                        );
                        continue;
                    }
                    _ => {
                        let Some(&(kind, _)) = BLOCKS.iter().find(|&&(_, name)| name == tag) else {
                            nodes.extend(children(child, marks, depth + 1, bytes, extensions));
                            continue;
                        };
                        json!({"type":kind})
                    }
                },
                false,
            )
        };
        if is_mark {
            // Bound copies of an attribute shared by many text nodes and breaks.
            let cost = node["attrs"]
                .as_object()
                .into_iter()
                .flat_map(Map::values)
                .filter_map(Value::as_str)
                .map(str::len)
                .sum();
            marks.push((node, cost));
            nodes.extend(children(child, marks, depth + 1, bytes, extensions));
            marks.pop();
            continue;
        }
        block_attributes(&mut node, attributes);
        node["content"] = Value::Array(children(child, marks, depth + 1, bytes, extensions));
        nodes.push(node);
    }
    nodes
}

fn inline(mut node: Value, marks: &[(Value, usize)], bytes: &mut usize) -> Value {
    let applied = marks.iter().filter_map(|(mark, cost)| {
        *bytes = bytes.checked_sub(*cost)?;
        Some(mark.clone())
    });
    node["marks"] = Value::Array(applied.collect());
    node
}

fn integer(value: &str) -> Option<u64> {
    let value = value.trim_matches(TRIM_CHARACTERS);
    value
        .bytes()
        .all(|byte| byte.is_ascii_digit())
        .then(|| value.parse().ok())
        .flatten()
}

fn block_attributes(node: &mut Value, attributes: &Value) {
    match node["type"].as_str() {
        Some("paragraph" | "heading") => {
            if let Some(alignment) = attributes["style"].as_str().and_then(|style| {
                style.split(';').find_map(|rule| {
                    let (property, value) = rule.split_once(':')?;
                    (property.trim().eq_ignore_ascii_case("text-align")
                        && value.trim().bytes().all(|byte| byte.is_ascii_alphabetic()))
                    .then(|| value.trim().to_ascii_lowercase())
                })
            }) {
                node["attrs"]["textAlign"] = alignment.into();
            }
        }
        Some("grid") => {
            node["attrs"]["data-cols"] = attributes["data-cols"].as_str().and_then(integer).into();
            node["attrs"]["data-from-breakpoint"] = attributes["data-from-breakpoint"].clone();
        }
        Some("gridColumn") => {
            node["attrs"]["data-col-span"] = attributes["data-col-span"]
                .as_str()
                .and_then(integer)
                .into();
        }
        Some("tableHeader" | "tableCell") => {
            for key in ["rowspan", "colspan"] {
                node["attrs"][key] = attributes[key].as_str().and_then(integer).into();
            }
            if let Some(widths) = attributes["data-colwidth"]
                .as_str()
                .or_else(|| attributes["colwidth"].as_str())
                .filter(|widths| widths.len() <= 600)
            {
                node["attrs"]["colwidth"] = widths
                    .split(',')
                    .take(101)
                    .map(integer)
                    .collect::<Vec<_>>()
                    .into();
            }
        }
        _ => {}
    }
}

pub(super) fn sanitize(
    markup: &str,
    settings: &RichContent,
    images: &HashMap<String, String>,
    blocks: &HashMap<String, String>,
) -> String {
    let mut output = String::new();
    if let Some(tree) = tree(markup)
        && let Some(root) = tree.root().first_child()
    {
        sanitize_children(root, settings, images, blocks, 0, &mut output);
    }
    output
}

#[expect(
    clippy::too_many_lines,
    reason = "the sanitizer handles each allowed element in one place"
)]
fn sanitize_children(
    parent: NodeRef<'_, Node>,
    settings: &RichContent,
    images: &HashMap<String, String>,
    blocks: &HashMap<String, String>,
    depth: usize,
    output: &mut String,
) {
    if depth >= MAX_HTML_DEPTH {
        return;
    }
    for child in parent.children() {
        let element = match child.value() {
            Node::Text(text) => {
                escape_into(text, output);
                continue;
            }
            Node::Ignored => continue,
            Node::Element(element) => element,
        };
        let tag = element.name.local.as_ref();
        if matches!(
            tag,
            "script" | "style" | "template" | "noscript" | "svg" | "math"
        ) {
            continue;
        }
        let attrs = &element.attributes;
        let token = match tag {
            "div" => &attrs["data-block"],
            "span" => &attrs["data-reference"],
            _ => &Value::Null,
        };
        if let Some(block) = token.as_str().and_then(|token| blocks.get(token)) {
            output.push_str(block);
            continue;
        }
        if tag == "img" {
            if let Some(image) = attrs["data-image"]
                .as_str()
                .and_then(|token| images.get(token))
            {
                output.push_str(image);
            }
            continue;
        }
        if !matches!(
            tag,
            "p" | "div"
                | "span"
                | "br"
                | "hr"
                | "blockquote"
                | "ul"
                | "ol"
                | "li"
                | "pre"
                | "code"
                | "h1"
                | "h2"
                | "h3"
                | "h4"
                | "h5"
                | "h6"
                | "table"
                | "thead"
                | "tbody"
                | "tfoot"
                | "tr"
                | "th"
                | "td"
                | "details"
                | "summary"
                | "a"
                | "small"
                | "sub"
                | "sup"
                | "mark"
                | "strong"
                | "em"
                | "b"
                | "i"
                | "s"
                | "u"
                | "del"
                | "ins"
                | "kbd"
                | "abbr"
                | "time"
                | "cite"
                | "q"
                | "aside"
                | "section"
                | "article"
                | "figure"
                | "figcaption"
        ) || (tag == "a"
            && !attrs["href"]
                .as_str()
                .is_some_and(|href| settings.allows_link(href)))
        {
            sanitize_children(child, settings, images, blocks, depth + 1, output);
            continue;
        }
        let _ = write!(output, "<{tag}");
        for (key, value) in attrs.as_object().into_iter().flatten() {
            let Some(value) = value.as_str() else {
                continue;
            };
            if safe_attribute(tag, key, value, attrs) {
                let _ = write!(output, " {key}=\"");
                escape_into(value, output);
                output.push('"');
            }
        }
        if tag == "a" && attrs["target"] == "_blank" {
            output.push_str(" rel=\"noopener noreferrer\"");
        }
        output.push('>');
        if !matches!(tag, "br" | "hr") {
            sanitize_children(child, settings, images, blocks, depth + 1, output);
            let _ = write!(output, "</{tag}>");
        }
    }
}

fn safe_attribute(tag: &str, key: &str, value: &str, attributes: &Value) -> bool {
    let token = |text: &str| {
        !text.is_empty()
            && text
                .bytes()
                .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-'))
    };
    match key {
        "href" => tag == "a",
        "target" => tag == "a" && value == "_blank",
        "class" => value.split(' ').all(token),
        "start" => tag == "ol" && value.parse::<i32>().is_ok(),
        "rowspan" | "colspan" => {
            matches!(tag, "td" | "th") && matches!(integer(value), Some(1..=100))
        }
        "data-colwidth" => {
            matches!(tag, "td" | "th")
                && value.split(',').count() <= 100
                && value
                    .split(',')
                    .all(|width| matches!(integer(width), Some(0..=10000)))
        }
        "data-cols" => tag == "div" && matches!(integer(value), Some(1..=24)),
        "data-col-span" => tag == "div" && matches!(integer(value), Some(1..=12)),
        "data-from-breakpoint" => {
            tag == "div" && matches!(value, "default" | "sm" | "md" | "lg" | "xl" | "2xl")
        }
        "data-color" => color::valid(value) || (value.len() <= 128 && token(value)),
        "style" => match tag {
            "p" | "h1" | "h2" | "h3" | "h4" | "h5" | "h6" => matches!(
                value
                    .strip_prefix("text-align: ")
                    .and_then(|alignment| alignment.strip_suffix(';')),
                Some("center" | "start" | "end" | "left" | "right" | "justify")
            ),
            "mark" => value
                .strip_prefix("background-color: ")
                .and_then(|color| color.strip_suffix(';'))
                .is_some_and(color::valid),
            "span" => value
                .strip_prefix("--color: ")
                .and_then(|colors| colors.split_once("; --dark-color: "))
                .is_some_and(|(light, dark)| color::valid(light) && color::valid(dark)),
            "div" => {
                attributes["data-cols"]
                    .as_str()
                    .and_then(integer)
                    .is_some_and(|cols| {
                        (1..=24).contains(&cols)
                            && value == format!("--cols: repeat({cols}, minmax(0, 1fr));")
                    })
                    || attributes["data-col-span"]
                        .as_str()
                        .and_then(integer)
                        .is_some_and(|span| {
                            (1..=12).contains(&span)
                                && value == format!("--col-span: span {span} / span {span};")
                        })
            }
            _ => false,
        },
        _ => {
            (matches!(key, "title" | "datetime") || key.strip_prefix("data-").is_some_and(token))
                && value.chars().count() <= 512
                && plugin::valid_text(value)
        }
    }
}

struct Element {
    name: QualName,
    attributes: Value,
    integration_point: bool,
}

enum Node {
    Element(Element),
    Text(StrTendril),
    Ignored,
}

impl Node {
    fn is_block(&self) -> bool {
        matches!(self, Self::Element(element) if matches!(element.name.local.as_ref(),
            "p" | "div" | "blockquote" | "ul" | "ol" | "pre" | "hr" | "h1" | "h2" | "h3" | "h4" | "h5" | "h6" | "details" | "table"))
    }
}

// `html5ever` handles all HTML tree construction and error recovery. The arena drops
// without recursion. Limit copies of attributes on reconstructed formatting elements.
struct Document {
    tree: RefCell<Tree<Node>>,
    elements: Cell<usize>,
    attribute_bytes: Cell<usize>,
}

impl Document {
    fn insert(&self, target: NodeId, child: NodeOrText<NodeId>, before: bool) {
        let mut tree = self.tree.borrow_mut();
        let mut target = tree.get_mut(target).expect("parser node");
        match child {
            NodeOrText::AppendNode(id) => {
                if before {
                    target.insert_id_before(id);
                } else {
                    target.append_id(id);
                }
            }
            NodeOrText::AppendText(text) => {
                let previous = if before {
                    target.prev_sibling()
                } else {
                    target.last_child()
                };
                if let Some(mut previous) = previous
                    && let Node::Text(contents) = previous.value()
                {
                    contents.push_tendril(&text);
                } else if before {
                    target.insert_before(Node::Text(text));
                } else {
                    target.append(Node::Text(text));
                }
            }
        }
    }
}

impl TreeSink for Document {
    type Handle = NodeId;
    type Output = Tree<Node>;
    type ElemName<'a> = Ref<'a, QualName>;

    fn finish(self) -> Self::Output {
        self.tree.into_inner()
    }

    fn get_document(&self) -> NodeId {
        self.tree.borrow().root().id()
    }

    fn elem_name<'a>(&'a self, target: &'a NodeId) -> Self::ElemName<'a> {
        Ref::map(self.tree.borrow(), |tree| {
            match tree.get(*target).expect("parser node").value() {
                Node::Element(element) => &element.name,
                _ => unreachable!("only elements have names"),
            }
        })
    }

    fn create_element(
        &self,
        name: QualName,
        attributes: Vec<Attribute>,
        flags: ElementFlags,
    ) -> NodeId {
        let data = Element {
            name,
            attributes: Value::Object(
                attributes
                    .into_iter()
                    .filter_map(|attribute| {
                        let remaining = self
                            .attribute_bytes
                            .get()
                            .saturating_sub(attribute.name.local.len() + attribute.value.len());
                        self.attribute_bytes.set(remaining);
                        (remaining > 0).then(|| {
                            (
                                attribute.name.local.to_string(),
                                Value::String(attribute.value.to_string()),
                            )
                        })
                    })
                    .collect(),
            ),
            integration_point: flags.mathml_annotation_xml_integration_point,
        };
        self.elements.set(self.elements.get() + 1);
        let mut tree = self.tree.borrow_mut();
        let mut element = tree.orphan(Node::Element(data));
        if flags.template {
            element.append(Node::Ignored);
        }
        element.id()
    }

    fn is_mathml_annotation_xml_integration_point(&self, handle: &NodeId) -> bool {
        matches!(self.tree.borrow().get(*handle).expect("parser node").value(), Node::Element(element) if element.integration_point)
    }

    fn get_template_contents(&self, target: &NodeId) -> NodeId {
        self.tree
            .borrow()
            .get(*target)
            .and_then(|node| node.first_child())
            .expect("template contents")
            .id()
    }

    fn same_node(&self, left: &NodeId, right: &NodeId) -> bool {
        left == right
    }

    fn append(&self, parent: &NodeId, child: NodeOrText<NodeId>) {
        self.insert(*parent, child, false);
    }

    fn append_before_sibling(&self, sibling: &NodeId, child: NodeOrText<NodeId>) {
        self.insert(*sibling, child, true);
    }

    fn append_based_on_parent_node(
        &self,
        element: &NodeId,
        previous: &NodeId,
        child: NodeOrText<NodeId>,
    ) {
        if self
            .tree
            .borrow()
            .get(*element)
            .expect("parser node")
            .parent()
            .is_some()
        {
            self.append_before_sibling(element, child);
        } else {
            self.append(previous, child);
        }
    }

    fn remove_from_parent(&self, target: &NodeId) {
        self.tree
            .borrow_mut()
            .get_mut(*target)
            .expect("parser node")
            .detach();
    }

    fn reparent_children(&self, node: &NodeId, parent: &NodeId) {
        self.tree
            .borrow_mut()
            .get_mut(*parent)
            .expect("parser node")
            .reparent_from_id_append(*node);
    }

    fn create_comment(&self, _: StrTendril) -> NodeId {
        self.tree.borrow_mut().orphan(Node::Ignored).id()
    }

    fn create_pi(&self, _: StrTendril, _: StrTendril) -> NodeId {
        self.tree.borrow_mut().orphan(Node::Ignored).id()
    }

    // Document metadata and late attributes on the html/body elements are not editor content.
    fn add_attrs_if_missing(&self, _: &NodeId, _: Vec<Attribute>) {}
    fn append_doctype_to_document(&self, _: StrTendril, _: StrTendril, _: StrTendril) {}
    fn set_quirks_mode(&self, _: QuirksMode) {}
    fn parse_error(&self, _: Cow<'static, str>) {}
}
