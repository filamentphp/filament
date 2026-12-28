//! Rich editor storage, visible text validation and safe rendering.

mod common;

use filament::Context;
use filament::expression::{state, when};
use filament::forms::{RichContent, RichContentRenderer, RichEditor, TextInput, Textarea};
use filament::schemas::{Component, Section, Text};
#[cfg(feature = "database")]
use laravel::model::model;
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{METHODS, PAGE, Submission, Submitted};

#[cfg(feature = "database")]
#[model]
struct Post {
    id: u64,
    body: String,
}

fn raw(html: &str) -> Value {
    json!({"document":RichContentRenderer::new(html).to_array().to_string()})
}

#[test]
fn stored_html_uses_browser_recovery_and_safe_links() {
    let examples: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/rich-editor.json"))
            .expect("rich editor examples");
    for example in examples {
        assert_eq!(
            RichContentRenderer::new(example["html"].clone()).to_html(),
            example["expected"]
        );
    }
}

#[laravel::test]
async fn plain_and_rich_text_need_separate_paths_even_when_one_is_hidden() {
    for editor_first in [false, true] {
        for editor_hidden in [false, true] {
            let mut fields: [Component; 2] = [
                Textarea::new("body")
                    .key("plain")
                    .hidden(!editor_hidden)
                    .into(),
                RichEditor::new("body")
                    .key("rich")
                    .hidden(editor_hidden)
                    .into(),
            ];
            if editor_first {
                fields.reverse();
            }
            let app = common::form_app(
                Submitted::default()
                    .form()
                    .schema([Section::new("Post").state_path("post").schema(fields)]),
            );
            app.get(PAGE).await.assert_status(500).assert_see(
                "the fields at [post.body] use different browser state formats; give them separate state paths",
            );
        }
    }
}

#[laravel::test]
async fn malformed_browser_documents_fail_at_the_nested_field_before_hooks_and_submission() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([
        Section::new("Post").state_path("post").schema([
            RichEditor::new("body").after_state_updated(|_: Context| async move {
                panic!("invalid state reached the hook")
            }),
        ]),
    ]));
    for value in [
        json!("<p>Draft</p>"),
        json!({"type":"doc","content":[]}),
        json!({"document":"{"}),
        json!({"document":"[]"}),
        json!({"document":"\"<p>Draft</p>\""}),
        json!({"document":"{\"type\":\"doc\"}"}),
        json!({"document":"{\"type\":\"paragraph\",\"content\":[]}"}),
        json!({"document":"{\"type\":\"doc\",\"content\":[]} null"}),
    ] {
        for (state, old) in [(value.clone(), Value::Null), (Value::Null, value)] {
            app.post(METHODS)
                .json(json!({
                    "component":"settings", "method":"submit", "updated":["post.body"],
                    "state":{"post.body":state}, "old":{"post.body":old}
                }))
                .await
                .assert_status(422)
                .assert_invalid(&["post.body"]);
        }
    }
    assert!(submitted.get().is_none());
}

#[laravel::test]
async fn forged_html_is_rejected_before_a_sibling_can_render_the_editor_state() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("preview")
                .default(|context: Context| async move {
                    let body = context.get("body");
                    assert!(!body.is_string(), "forged HTML reached the default");
                    Ok(RichContentRenderer::new(body).to_text())
                })
                .hidden(|context: Context| async move {
                    let body = context.get("body");
                    assert!(
                        !body.is_string(),
                        "forged HTML reached the visibility callback"
                    );
                    Ok(RichContentRenderer::new(body).to_text().is_empty())
                }),
            RichEditor::new("body"),
        )),
    );
    for state in [
        json!({"body":"<p>Forged</p>"}),
        json!({"body":"<p>Forged</p>", "preview":"Draft"}),
    ] {
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_status(422)
            .assert_invalid(&["body"]);
    }
    app.post(METHODS)
        .json(common::submit(json!({"body":raw("<p>Draft</p>")})))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().unwrap()["preview"], "Draft");
}

#[laravel::test]
async fn switching_a_plain_field_to_an_editor_checks_the_retained_input_but_not_server_writes() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema((
        TextInput::new("format").after_state_updated(|context: Context| async move {
            if context.get("format") == "write" {
                context.set("body", "<p>From the server</p>");
            }
            context.set("format", "rich");
            Ok(())
        }),
        Section::new("Post").schema(|context: Context| async move {
            let field: Component = if context.get("format") == "rich" {
                RichEditor::new("body")
                    .after_state_updated(|_: Context| async move {
                        panic!("invalid state reached the newly selected editor's hook")
                    })
                    .into()
            } else {
                TextInput::new("body").into()
            };
            Ok([field])
        }),
    )));
    let request = |format: &str, updated: &[&str]| {
        json!({
            "component":"settings", "method":"submit", "updated":updated,
            "state":{"format":format, "body":"<p>Draft</p>"}
        })
    };
    for request in [
        request("rich", &[]),
        request("plain", &["format"]),
        request("plain", &["format", "body"]),
    ] {
        app.post(METHODS)
            .json(request)
            .await
            .assert_status(422)
            .assert_invalid(&["body"]);
    }
    assert!(submitted.get().is_none());
    app.post(METHODS)
        .json(request("write", &["format"]))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().unwrap()["body"], "<p>From the server</p>");
}

#[laravel::test]
async fn long_posts_travel_as_one_value_and_submit_the_edited_html() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            RichEditor::new("body")
                .default("<p>A</p>".repeat(84))
                .required(true),
            RichEditor::new("summary").json(true),
        ]),
    );
    let response = app.get(PAGE).header("x-inertia", "true").await;
    let old = &response.assert_ok().json()["props"]["page"]["schema"][0]["props"]["state"];
    assert_eq!(old["summary"], Value::Null);
    let mut document = RichContentRenderer::new(old["body"].clone()).to_array();
    assert_eq!(old["body"], json!({"document": document.to_string()}));
    assert_eq!(document["content"][83]["content"][0]["text"], "A");
    document["content"][83]["content"][0]["text"] = "B".into();
    app.post(METHODS)
        .json(json!({
            "component":"settings", "method":"submit", "old":old, "updated":["body"],
            "state":{"body":{"document":document.to_string()}, "summary":null}
        }))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap()["body"],
        "<p>A</p>".repeat(83) + "<p>B</p>"
    );
}

#[test]
fn raw_state_only_decodes_a_single_document_wrapper_and_normalizes_its_contents() {
    let mut document = RichContentRenderer::new("<p><a href='/hours'>Read</a></p>").to_array();
    document["content"][0]["content"][0]["marks"][0]["attrs"]["href"] =
        "javascript:attack()".into();
    let encoded = document.to_string();
    let raw = json!({"document":encoded});
    assert_eq!(
        RichContentRenderer::new(raw.clone()).to_html(),
        "<p>Read</p>"
    );
    for invalid in [
        json!({"document":encoded,"other":true}),
        json!({"document":document}),
        json!({"document":raw.to_string()}),
        json!({"document":"\"<p>Read</p>\""}),
        json!({"document":format!("[{encoded}]")}),
        json!({"document":format!("{encoded} null")}),
        json!({"document":"{"}),
    ] {
        assert_eq!(RichContentRenderer::new(invalid).to_html(), "");
    }
}

#[test]
fn raw_state_round_trips_deep_documents_but_rejects_excessive_json_nesting() {
    let text = "\"[\\{".repeat(250);
    let html = format!(
        "{}<p><a href='/hours'>{text}</a></p>{}",
        "<blockquote>".repeat(97),
        "</blockquote>".repeat(97)
    );
    let document = RichContentRenderer::new(html).to_array();
    let raw = json!({"document":document.to_string()});
    let renderer = RichContentRenderer::new(raw);
    assert_eq!(renderer.to_text(), text);
    assert_eq!(renderer.to_array(), document);

    let encoded = format!(
        r#"{{"type":"doc","content":[{{"type":"text","text":"Read"}}],"ignored":{}0{}}}"#,
        "[".repeat(5000),
        "]".repeat(5000)
    );
    assert_eq!(
        RichContentRenderer::new(json!({"document":encoded})).to_html(),
        ""
    );
}

#[cfg(feature = "database")]
#[laravel::test]
async fn typed_editors_choose_json_storage_while_other_fields_keep_the_json_validation_rule() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema((
        RichEditor::new(Post::body).json(true),
        TextInput::new("metadata").json(),
    )));
    let request = |metadata: &str| common::submit(json!({"body":raw("Post"), "metadata":metadata}));
    app.post(METHODS)
        .json(request("invalid"))
        .await
        .assert_errors(&["metadata"]);
    app.post(METHODS)
        .json(request("{}"))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap()["body"],
        RichContentRenderer::new("Post").to_array()
    );
}

#[laravel::test]
async fn both_formats_render_only_supported_formatting_and_safe_link_attributes() {
    let content = RichContent::new().link_protocols(["https", "javascript"]);
    let renderer = content.renderer(concat!(
        "<h2>Opening hours</h2><ol start=\"3\"><li>",
        "<a href=\"/may?x=1&amp;y=2\" target=\"_blank\" onclick=\"attack()\">May</a></li>",
        "<li><a href=\"java&#9;script:alert(1)\">June</a><svg>hidden</svg></li></ol>"
    ));
    let html = concat!(
        "<h2>Opening hours</h2><ol start=\"3\"><li><p>",
        "<a href=\"/may?x=1&amp;y=2\" target=\"_blank\" rel=\"noopener noreferrer\">May</a>",
        "</p></li><li><p>June</p></li></ol>"
    );
    assert_eq!(renderer.to_html(), html);
    assert_eq!(content.renderer(renderer.to_array()).to_html(), html);
    assert_eq!(renderer.to_text(), "Opening hours\nMay\nJune");

    let app = common::form_app(Submitted::default().form().schema([Text::new(renderer)]));
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.props.content",
        json!({"html": html, "plain": "Opening hours May June"}),
    );
}

#[test]
fn malformed_nodes_are_dropped_and_stored_text_is_escaped() {
    let renderer = RichContentRenderer::new(json!({"type":"doc", "content":[
        {"type":"heading", "attrs":{"level":"2 onclick=attack()"}, "content":[
            {"type":"text", "text":["bad"]},
            {"type":"text", "text":"<script>", "marks":[
                {"type":"link", "attrs":{"href":"//elsewhere.test"}},
                {"type":"bold", "attrs":{"onclick":"attack()"}}
            ]}
        ]},
        {"type":"script"}
    ]}));
    assert_eq!(
        renderer.to_html(),
        "<h1><strong>&lt;script&gt;</strong></h1>"
    );
    assert_eq!(
        renderer.to_array(),
        json!({"type":"doc", "content":[
            {"type":"heading", "attrs":{"level":1}, "content":[
                {"type":"text", "text":"<script>", "marks":[{"type":"bold"}]}
            ]}
        ]})
    );
}

#[test]
fn wrappers_preserve_paragraphs_and_inline_code_excludes_other_marks() {
    let renderer = RichContentRenderer::new(concat!(
        "<div><p>One<br>two</p><div><b><code>Three</code></b></div>",
        "<blockquote><p><i><strong>Four</strong></i></p></blockquote>",
        "<pre><code>  &lt;a&gt;\n  b</code></pre><hr><ul><li>Five<li>Six</ul></div>"
    ));
    assert_eq!(
        renderer.to_html(),
        concat!(
            "<p>One<br>two</p><p><code>Three</code></p>",
            "<blockquote><p><strong><em>Four</em></strong></p></blockquote>",
            "<pre><code>  &lt;a&gt;\n  b</code></pre><hr><ul><li><p>Five</p></li><li><p>Six</p></li></ul>"
        )
    );
    assert_eq!(
        renderer.to_text(),
        "One\ntwo\nThree\nFour\n  <a>\n  b\n\nFive\nSix"
    );
}

#[test]
fn text_directly_inside_a_table_moves_before_its_cells() {
    let markup = "<table>before<tr><td>cell</td></tr>after</table>";
    assert_eq!(
        RichContentRenderer::new(markup).to_html(),
        "<p>beforeaftercell</p>"
    );
}

#[laravel::test]
async fn inline_spaces_count_towards_length_but_unicode_whitespace_alone_is_blank() {
    assert_eq!(
        RichContentRenderer::new("<p>A</p>&nbsp;<p>B</p>").to_text(),
        "A\n\u{a0}\nB"
    );
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([
        RichEditor::new("body").required(true).length(10),
        RichEditor::new("summary").json(true),
    ]));
    let blank = raw("<p>&nbsp;</p>");
    app.post(METHODS)
        .json(common::submit(json!({"body":blank})))
        .await
        .assert_json_path("errors.body", "The body field is required.");

    let body = raw("<p>A  B\t\n&#13;C</p>\n  <p>D</p>");
    app.post(METHODS)
        .json(common::submit(json!({"body":body, "summary":blank})))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"body":"<p>A  B   C</p><p>D</p>", "summary":null})
    );
}

#[test]
fn renderer_overrides_survive_replacing_the_content_and_can_be_removed() {
    let content = RichContent::new().link_protocols(["https"]);
    let renderer = RichContentRenderer::default()
        .link_protocols(["tel", "javascript"])
        .rich_content(content)
        .content("<a href='tel:123'>Call</a><a href='HTTPS://example.org'>Read</a>");
    assert_eq!(
        renderer.to_html(),
        "<p><a href=\"tel:123\">Call</a>Read</p>"
    );
    let renderer = renderer.without_content();
    assert_eq!(renderer.to_array(), json!({"type":"doc", "content":[]}));
    let renderer =
        renderer.content("<a href='tel:123'>Call</a><a href='HTTPS://example.org'>Read</a>");
    assert_eq!(
        renderer.to_html(),
        "<p><a href=\"tel:123\">Call</a>Read</p>"
    );
    assert_eq!(
        renderer.without_link_protocols().to_html(),
        "<p>Call<a href=\"HTTPS://example.org\">Read</a></p>"
    );
    for url in [
        "",
        "//host",
        "\\host",
        "data:text/html,test",
        "java\tscript:link",
        "/foo\u{85}bar",
        "a b",
    ] {
        assert!(!content.allows_link(url), "{url:?}");
    }
    for url in [
        "#fragment",
        "?a=mailto:",
        "../path:123",
        "https://example.org",
    ] {
        assert!(content.allows_link(url), "{url:?}");
    }
    assert!(RichContent::new().allows_link("mailto:team:events@example.org"));
}

#[test]
fn a_hard_break_keeps_the_same_marks_as_its_neighbors_without_duplicates() {
    let renderer =
        RichContentRenderer::new("<b><strong><a href='/hours'>May<br>June</a></strong></b>");
    let document = renderer.to_array();
    let marks = json!([
        {"type":"link","attrs":{"href":"/hours","target":null}}, {"type":"bold"}
    ]);
    let children = &document["content"][0]["content"];
    assert_eq!(children[0]["marks"], marks);
    assert_eq!(children[1], json!({"type":"hardBreak","marks":marks}));
    assert_eq!(children[2]["marks"], marks);
    assert_eq!(renderer.to_html().matches("href=\"/hours\"").count(), 3);
}

#[test]
fn deeply_nested_content_and_repeated_long_links_are_bounded() {
    let html = format!(
        "{}ignored{}kept",
        "<span>".repeat(200),
        "</span>".repeat(200)
    );
    assert_eq!(RichContentRenderer::new(html).to_html(), "<p>kept</p>");
    let excessive = format!("start{}ignored", "<div>".repeat(50_000));
    assert_eq!(RichContentRenderer::new(excessive).to_html(), "");
    let article = "<p>Weekend 🙂</p>".repeat(5_000);
    assert_eq!(
        RichContentRenderer::new(article.as_str()).to_html(),
        article
    );

    let mut nested = json!({"type":"text", "text":"ignored"});
    for _ in 0..120 {
        let mut parent = json!({"type":"blockquote"});
        parent["content"] = Value::Array(vec![nested]);
        nested = parent;
    }
    let mut document = json!({"type":"doc"});
    document["content"] = Value::Array(vec![nested]);
    assert_eq!(RichContentRenderer::new(document).to_html(), "");

    for length in [65_536, 150_000] {
        let url = format!("/{}", "a".repeat(length));
        let html = format!("<a href='{url}'>{}</a>", "<b>x</b>".repeat(128));
        let allowed = (html.len() * 10).max(1_000_000) / url.len();
        let renderer = RichContentRenderer::new(html);
        let output = renderer.to_html();
        assert_eq!(output.matches("<a href=").count(), allowed);
        assert_eq!(output.matches("<strong>x</strong>").count(), 128);
        assert_eq!(renderer.to_text(), "x".repeat(128));
    }
}

#[laravel::test]
async fn one_field_can_override_shared_storage_without_changing_its_siblings() {
    let content = RichContent::new().json(true).link_protocols(["https"]);
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            RichEditor::new("html").json(false).rich_content(content),
            RichEditor::new("html").key("alternate").hidden(true),
            RichEditor::new("document")
                .rich_content(content)
                .json(false)
                .without_json()
                .link_protocols(["http"])
                .without_link_protocols(),
            RichEditor::new("plain")
                .rich_content(content)
                .without_rich_content(),
        ]),
    );
    app.post(METHODS)
        .json(common::submit(json!({
            "html":raw("One"), "document":raw("<a href='http://example.org'>Two</a>"), "plain":raw("Three")
        })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({
            "html":"<p>One</p>", "document":content.renderer("Two").to_array(), "plain":"<p>Three</p>"
        })
    );
}

#[laravel::test]
async fn defaults_and_submissions_use_the_fields_context_and_count_visible_text() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("format").default("json"),
            RichEditor::new("body")
                .default("<p><a href='http://example.org'>Hi</a></p>")
                .json(state("format").is("json"))
                .link_protocols(|context: Context| async move {
                    assert_eq!(context.get("format"), "json");
                    Ok(vec!["https".to_owned(), "javascript".to_owned()])
                })
                .loading_placeholder(when(state("format").is("json"), "Loading…", "Wait"))
                .length(|_| async { Ok(3) })
                .validation_messages([("size", "Use three characters.")]),
        )),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state.body",
            json!({"document":RichContentRenderer::new("Hi").to_array().to_string()}),
        )
        .equals(
            "page.schema.0.schema.1.props.linkProtocols",
            json!(["https"]),
        )
        .equals(
            "page.schema.0.schema.1.props.loadingPlaceholder",
            "Loading…",
        );
    let request = |body: &str| common::submit(json!({"format":"json", "body":raw(body)}));
    let error = app.post(METHODS).json(request("<p>🙂</p>")).await;
    assert_eq!(
        error.assert_ok().json()["errors"]["body"],
        "Use three characters."
    );
    let body = "<p>🙂<br>&amp;</p>";
    app.post(METHODS)
        .json(request(body))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap()["body"],
        RichContentRenderer::new(body).to_array()
    );
}
