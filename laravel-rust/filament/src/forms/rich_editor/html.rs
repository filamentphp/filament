use std::borrow::Cow;
use std::cell::{Cell, Ref, RefCell};

use ego_tree::{NodeId, NodeRef, Tree};
use html5ever::tendril::{StrTendril, TendrilSink};
use html5ever::tree_builder::{ElementFlags, NodeOrText, QuirksMode, Tracer, TreeSink};
use html5ever::{Attribute, ParseOpts, QualName, local_name, ns, parse_fragment};
use serde_json::{Value, json};

use super::renderer::{BLOCKS, MARKS, MAX_DEPTH, TRIM_CHARACTERS};

struct OpenHandles(Cell<usize>);

impl Tracer for OpenHandles {
    type Handle = NodeId;

    fn trace_handle(&self, _: &NodeId) {
        self.0.set(self.0.get() + 1);
    }
}

pub(super) fn parse(markup: &str) -> Option<Value> {
    let mut parser = parse_fragment(
        Document {
            tree: RefCell::new(Tree::new(Node::Ignored)),
            elements: Cell::new(0),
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
        if handles.0.get() > 512 || parser.tokenizer.sink.sink.elements.get() > 4 * tags + 1000 {
            return None;
        }
        remaining = rest;
    }
    let tree = parser.finish();

    let mut bytes = markup.len().saturating_mul(10).max(1_000_000);
    let mut document = json!({"type":"doc"});
    document["content"] = Value::Array(children(
        tree.root().first_child()?,
        [None; MARKS.len()],
        0,
        &mut bytes,
    ));
    Some(document)
}

type Marks<'a> = [Option<&'a Element>; MARKS.len()];

fn children<'a>(
    parent: NodeRef<'a, Node>,
    marks: Marks<'a>,
    depth: usize,
    bytes: &mut usize,
) -> Vec<Value> {
    let mut nodes = Vec::new();
    if depth >= MAX_DEPTH {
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
        let tag = match element.name.local.as_ref() {
            "script" | "style" | "template" | "noscript" | "svg" | "math" => continue,
            "br" => {
                nodes.push(inline(json!({"type":"hardBreak"}), marks, bytes));
                continue;
            }
            "b" => "strong",
            "i" => "em",
            "del" | "strike" => "s",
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

        let mut node = match tag {
            "h1" | "h2" | "h3" | "h4" | "h5" | "h6" => {
                json!({"type":"heading", "attrs":{"level":tag.as_bytes()[1] - b'0'}})
            }
            "ol" => json!({"type":"orderedList", "attrs":{"start":element.start}}),
            "pre" => {
                let text: String = child
                    .descendants()
                    .filter_map(|node| match node.value() {
                        Node::Text(text) => Some(text.as_ref()),
                        _ => None,
                    })
                    .collect();
                nodes.push(json!({"type":"codeBlock", "content":[{"type":"text", "text":text}]}));
                continue;
            }
            _ => {
                let Some(&(kind, _)) = BLOCKS.iter().find(|&&(_, name)| name == tag) else {
                    let mut nested = marks;
                    if let Some(index) = MARKS.iter().position(|&(_, name)| name == tag) {
                        nested[index] = Some(element);
                    }
                    nodes.extend(children(child, nested, depth + 1, bytes));
                    continue;
                };
                json!({"type":kind})
            }
        };
        node["content"] = Value::Array(children(child, marks, depth + 1, bytes));
        nodes.push(node);
    }
    nodes
}

fn inline(mut node: Value, marks: Marks<'_>, bytes: &mut usize) -> Value {
    let applied = MARKS
        .into_iter()
        .zip(marks)
        .filter_map(|((kind, _), element)| {
            let element = element?;
            if kind != "link" {
                return Some(json!({"type":kind}));
            }
            // Charge each copy before expanding one href onto many text nodes and breaks.
            let href = element.href.as_deref()?;
            *bytes = bytes.checked_sub(href.len())?;
            let target = element.new_tab.then_some("_blank");
            Some(json!({"type":"link", "attrs":{"href":href, "target":target}}))
        });
    node["marks"] = Value::Array(applied.collect());
    node
}

struct Element {
    name: QualName,
    href: Option<StrTendril>,
    new_tab: bool,
    start: i64,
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
            "p" | "div" | "blockquote" | "ul" | "ol" | "pre" | "hr" | "h1" | "h2" | "h3" | "h4" | "h5" | "h6"))
    }
}

// `html5ever` handles all HTML tree construction and error recovery. The arena drops
// without recursion, and reconstructed formatting elements share their attribute buffers.
struct Document {
    tree: RefCell<Tree<Node>>,
    elements: Cell<usize>,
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
        let mut data = Element {
            name,
            href: None,
            new_tab: false,
            start: 1,
            integration_point: flags.mathml_annotation_xml_integration_point,
        };
        for attribute in attributes {
            match (data.name.local.as_ref(), attribute.name.local.as_ref()) {
                ("a", "href") => data.href = Some(attribute.value),
                ("a", "target") => data.new_tab = &*attribute.value == "_blank",
                ("ol", "start") => {
                    data.start = attribute
                        .value
                        .trim_matches(TRIM_CHARACTERS)
                        .parse()
                        .unwrap_or(1);
                }
                _ => {}
            }
        }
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
