//! Rich editor storage, visible text validation and safe rendering.

mod common;

use std::collections::BTreeMap;
use std::fmt::Write;
use std::io::Cursor;
use std::iter::repeat_n;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::builder::Block;
use filament::forms::{
    Builder, CustomBlock, Field, Form, Hidden, MentionProvider, MergeTagValue, Repeater,
    RichContent, RichContentCustomBlock, RichContentPlugin, RichContentRenderer, RichEditor,
    RichEditorTool, TextColor, TextInput, Textarea, TipTapExtension, ToolbarButton,
    ToolbarButtonGroup,
};
use filament::infolists::TextEntry;
use filament::schemas::{Component, Method, Modal, Section, Text};
use filament::{Context, HtmlString, Page, Panel, Schema, Upload};
use image::{DynamicImage, ImageFormat};
use laravel::http::client::Attachment;
#[cfg(feature = "database")]
use laravel::model::model;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel_core::html::escape;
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

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each label and attribute an editor receives"
)]
async fn editors_receive_ordered_labels_and_safe_attributes_but_not_render_values() {
    let provider = MentionProvider::new("@")
        .items(|_: Context| async { Ok([("8", "Ali"), ("0", "Ada"), ("00", "Salma")]) })
        .extra_attributes(|_: Context| async {
            Ok(BTreeMap::from([
                ("data-provider".to_owned(), json!("people")),
                ("aria-label".to_owned(), json!("User")),
                ("data-id".to_owned(), json!("forged")),
                ("data-hidden".to_owned(), json!(false)),
                ("data-record".to_owned(), json!({"id":1})),
                ("onclick".to_owned(), json!("alert(1)")),
                ("style".to_owned(), json!("display:none")),
                ("data-x onfocus".to_owned(), json!("alert(2)")),
            ]))
        })
        .no_items_message("No users")
        .no_search_results_message("No matches")
        .search_prompt("Find someone")
        .searching_message("Looking…")
        .url(|_, id, _| async move { Ok(format!("/users/{id}")) });
    let content = RichContent::new()
        .merge_tags([("name", "Private value")])
        .merge_tag_labels([("name", "Customer")])
        .mentions([provider]);
    let form = Form::new("post").schema((
        TextInput::new("format").default("email"),
        RichEditor::new("body")
            .rich_content(&content)
            .mentions([])
            .without_mentions()
            .merge_tags(["local"])
            .without_merge_tags()
            .active_panel("mergeTags")
            .sticky_panels(true),
        RichEditor::new("local")
            .rich_content(&content)
            .merge_tags(|context: Context| async move {
                Ok(vec![(
                    "subject",
                    context.get("format").as_str().unwrap().to_owned(),
                )])
            })
            .no_merge_tag_search_results_message(|_: Context| async {
                Ok(HtmlString::new("<b>No tags</b>"))
            })
            .mentions([
                MentionProvider::new("#")
                    .items([("bug", "Bug")])
                    .get_labels_using(|_, _| async { Ok([("bug", "New label")]) }),
                MentionProvider::new("!")
                    .get_search_results_using(|_, _| async { Ok([(1, "Issue")]) }),
            ]),
        RichEditor::new("disabled")
            .mentions([])
            .merge_tags(Vec::<&str>::new())
            .rich_content(&content),
    ));
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);
    let response = app.get(PAGE).header("X-Locale", "ar").await;
    let page = response.assert_inertia();
    let props = page.prop("page.schema.0.schema.1.props").unwrap();
    assert_eq!(
        props["mentions"],
        json!([{
            "triggerCharacter":"@", "items":[{"id":"8","label":"Ali"},{"id":"0","label":"Ada"},{"id":"00","label":"Salma"}],
            "isSearchable":false, "extraAttributes":{"data-provider":"people","aria-label":"User"},
            "noOptionsMessage":"No users", "noSearchResultsMessage":"No matches", "searchPrompt":"Find someone", "searchingMessage":"Looking…"
        }])
    );
    assert_eq!(
        props["mergeTags"],
        json!([{"id":"name","label":"Customer"}])
    );
    assert_eq!(props["toolbarButtons"][4], json!(["table", "mergeTags"]));
    assert_eq!(props["activePanel"], "mergeTags");
    assert_eq!(props["stickyPanels"], true);
    assert_eq!(
        props["noMergeTagSearchResultsMessage"],
        "لا توجد حقول دمج تتطابق مع بحثك."
    );
    assert!(!props.to_string().contains("Private value"));
    let local = page.prop("page.schema.0.schema.2.props").unwrap();
    assert_eq!(
        local["mergeTags"],
        json!([{"id":"subject","label":"email"}])
    );
    assert_eq!(
        local["noMergeTagSearchResultsMessage"],
        json!({"html":"<b>No tags</b>","plain":"No tags"})
    );
    assert_eq!(local["mentions"][0]["searchPrompt"], "ابدأ بالكتابة للبحث");
    assert_eq!(local["mentions"][0]["triggerCharacter"], "#");
    assert_eq!(local["mentions"][0]["isSearchable"], false);
    assert_eq!(local["mentions"][0]["hasDynamicLabels"], true);
    assert_eq!(local["mentions"][1]["isSearchable"], true);
    assert!(local["mentions"][1].get("hasDynamicLabels").is_none());
    let disabled = page.prop("page.schema.0.schema.3.props").unwrap();
    for key in ["mentions", "mergeTags", "activePanel"] {
        assert!(disabled.get(key).is_none());
    }
    assert_eq!(disabled["toolbarButtons"][4], json!(["table"]));
    let search = |field| {
        app.post(METHODS).json(common::call(
            field,
            "getMentionSearchResultsForJs",
            json!({"triggerCharacter":"@","search":"aLI"}),
            json!({}),
        ))
    };
    search("post.body")
        .await
        .assert_ok()
        .assert_json_path("result", json!([{"id":"8","label":"Ali"}]));
    search("post.disabled").await.assert_status(404);
}

#[laravel::test]
async fn reads_recheck_the_current_trigger_and_reject_malformed_or_oversized_input() {
    let reads = Arc::new(Mutex::new(Vec::new()));
    let batches = reads.clone();
    let provider = MentionProvider::new("@@")
        .get_search_results_using(|_, search| async move {
            Ok([
                (22, format!("{search} Smith")),
                (1, format!("{search} Adams")),
            ])
        })
        .get_labels_using(move |_, ids| {
            batches.lock().unwrap().push(ids);
            async { Ok([("0", "Zero"), ("00", "Double zero"), ("22", "Other user")]) }
        });
    let content =
        RichContent::new().mentions([provider, MentionProvider::new("#").items([(0, "Issue")])]);
    let editor =
        RichEditor::new("body")
            .rich_content(content)
            .mentions(|context: Context| async move {
                Ok((context.get("mode") != "public").then(Vec::<MentionProvider>::new))
            });
    let app = common::form_app(Form::new("post").schema((TextInput::new("mode"), editor)));
    let call = |method, arguments, mode: &str| {
        app.post(METHODS).json(common::call(
            "post.body",
            method,
            arguments,
            json!({"mode":mode,"body":null}),
        ))
    };
    let search = "getMentionSearchResultsForJs";
    let labels = "getMentionLabelsForJs";
    let query = json!({"triggerCharacter":"@@","search":"Ada"});
    call(search, query.clone(), "public")
        .await
        .assert_ok()
        .assert_json_path(
            "result",
            json!([{"id":"22","label":"Ada Smith"},{"id":"1","label":"Ada Adams"}]),
        );
    call(
        search,
        json!({"triggerCharacter":"@","search":"Ada"}),
        "public",
    )
    .await
    .assert_json_path("result", json!([]));
    let pair = json!({"triggerCharacter":"@@","id":"00"});
    let request = json!({"mentions":[pair,{"triggerCharacter":"@@","id":"0"},pair,{"triggerCharacter":"@","id":"22"},{"triggerCharacter":"#","id":"0"}]});
    call(labels, request.clone(), "public")
        .await
        .assert_json_path(
            "result",
            json!({"@@":{"00":"Double zero","0":"Zero"},"#":{"0":"Issue"}}),
        );
    call(search, query, "restricted")
        .await
        .assert_json_path("result", json!([]));
    call(labels, request, "restricted")
        .await
        .assert_json_path("result", json!({}));
    for arguments in [
        json!({"search":"A"}),
        json!({"triggerCharacter":0,"search":"A"}),
        json!({"triggerCharacter":"@@","search":[]}),
    ] {
        call(search, arguments, "public").await.assert_status(422);
    }
    for mentions in [
        json!("bad"),
        pair.clone(),
        json!([pair, 2]),
        json!([{"triggerCharacter":"@@","id":1}]),
        json!([{"triggerCharacter":[],"id":"1"}]),
        json!(vec![&pair; 101]),
    ] {
        call(labels, json!({"mentions":mentions}), "public")
            .await
            .assert_status(422);
    }
    assert_eq!(*reads.lock().unwrap(), [["00", "0"]]);
}

#[laravel::test]
async fn a_successful_search_and_label_read_do_not_authorize_a_later_submission() {
    let provider = MentionProvider::new("@")
        .get_search_results_using(|_, _| async { Ok([(1, "Ada")]) })
        .get_labels_using(|context, ids| async move {
            if context.request().header("x-member") == Some("1") {
                assert_eq!(ids.len(), 100);
                return Ok(vec![(1, "Ada")]);
            }
            assert_eq!(ids, ["1"]);
            Ok(vec![])
        });
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([RichEditor::new("body").mentions([provider])]),
    );
    let call = |method, arguments| {
        app.post(METHODS).header("x-member", "1").json(common::call(
            "settings.body",
            method,
            arguments,
            json!({"body":null}),
        ))
    };
    call(
        "getMentionSearchResultsForJs",
        json!({"triggerCharacter":"@", "search":"Ada"}),
    )
    .await
    .assert_json_path("result.0.id", "1");
    let mentions: Vec<_> = (1..=100)
        .map(|id| json!({"triggerCharacter":"@", "id":id.to_string()}))
        .collect();
    call("getMentionLabelsForJs", json!({"mentions":mentions}))
        .await
        .assert_json_path("result", json!({"@":{"1":"Ada"}}));
    let body = raw(r#"<p><a data-type="mention" data-id="1" href="/users/1">Ada</a></p>"#);
    app.post(METHODS)
        .json(common::submit(json!({"body":body})))
        .await
        .assert_errors(&["body"]);
    assert!(submitted.get().is_none());
}

#[test]
#[should_panic(expected = "unique, non-empty trigger")]
fn shared_mention_providers_reject_duplicate_triggers() {
    let _ = RichContent::new().mentions([MentionProvider::new("@"), MentionProvider::new("@")]);
}

#[laravel::test]
async fn dynamic_mention_providers_reject_duplicate_triggers() {
    let editor = RichEditor::new("body").mentions(|_: Context| async {
        Ok(vec![MentionProvider::new("@"), MentionProvider::new("@")])
    });
    let app = common::form_app(Form::new("post").schema([editor]));
    app.get(PAGE)
        .await
        .assert_status(500)
        .assert_see("unique, non-empty trigger");
}

#[laravel::test]
async fn the_merge_tag_trigger_is_reserved_only_when_the_editor_offers_merge_tags() {
    let content = RichContent::new()
        .mentions([MentionProvider::new("{{")])
        .merge_tags([("name", "Ada")]);
    let editor = RichEditor::new("body").rich_content(content);
    assert!(editor.validate().unwrap_err()[0].contains("used by merge tags"));
    let conflict = editor
        .clone()
        .mentions(|_: Context| async { Ok(vec![MentionProvider::new("{{")]) })
        .merge_tags(|_: Context| async { Ok(vec!["today"]) });
    let app = common::form_app(Form::new("post").schema([conflict]));
    app.get(PAGE)
        .await
        .assert_status(500)
        .assert_see("used by merge tags");
    for valid in [
        editor.clone().mentions([]),
        editor.clone().mentions([MentionProvider::new("{")]),
        editor.merge_tags(|_: Context| async { Ok(Vec::<&str>::new()) }),
    ] {
        let app = common::form_app(Form::new("post").schema([valid]));
        app.get(PAGE).await.assert_ok();
    }
}

#[laravel::test]
async fn unavailable_mentions_can_move_or_disappear_but_not_change_or_multiply() {
    let archived = json!({"type":"mention","attrs":{"char":"@","id":"01"}});
    let available = json!({"type":"mention","attrs":{"char":"@","id":"1"}});
    for as_json in [false, true] {
        let submitted = Submitted::default();
        let editor = RichEditor::new("body")
            .json(as_json)
            .default(r#"<p><span data-type="mention" data-id="01" data-char="@">Old</span></p>"#)
            .mentions(|context: Context| async move {
                Ok(if context.get("mode") == "restricted" {
                    vec![]
                } else {
                    vec![MentionProvider::new("@").items([(1, "Ada")])]
                })
            })
            .validation_messages([("mention", "Select an available person.")]);
        let app = common::form_app(submitted.form().schema((TextInput::new("mode"), editor)));
        let submit = |mode: &str, nodes: Value| {
            let document = json!({"type":"doc","content":[{"type":"paragraph","content":nodes}]});
            app.post(METHODS).json(common::submit(
                json!({"mode":mode,"body":{"document":document.to_string()}}),
            ))
        };
        submit("public", json!([archived, archived]))
            .await
            .assert_errors(&["body"])
            .assert_json_path("errors.body", "Select an available person.");
        submit("restricted", json!([available]))
            .await
            .assert_errors(&["body"]);
        submit(
            "public",
            json!([{"type":"mention","attrs":{"char":"@@","id":"1","label":"Ada"}}]),
        )
        .await
        .assert_errors(&["body"]);
        assert!(submitted.get().is_none());
        submit("public", json!([available, archived]))
            .await
            .assert_submitted();
        submit("restricted", json!([archived]))
            .await
            .assert_submitted();
        submit("public", json!([])).await.assert_submitted();
    }
}

#[laravel::test]
async fn submission_batches_distinct_ids_and_counts_ids_instead_of_labels_or_merge_values() {
    let reads = Arc::new(Mutex::new(Vec::new()));
    let batches = reads.clone();
    let provider = MentionProvider::new("@")
        .get_labels_using(move |_, ids| {
            batches.lock().unwrap().push(ids.clone());
            async move { Ok(ids.into_iter().map(|id| (id, "A long display name"))) }
        })
        .url(|_, _, _| async { Err::<String, _>(laravel::Error::msg("unexpected link")) });
    let content = RichContent::new()
        .json(true)
        .mentions([provider])
        .merge_tags([("name", || -> String { panic!("unexpected replacement") })]);
    let ids: Vec<_> = (0..=100).map(|id| id.to_string()).collect();
    let mut nodes = vec![json!({"type":"mergeTag","attrs":{"id":"name"}})];
    for id in ids.iter().chain(ids.first()) {
        nodes.push(json!({"type":"mention","attrs":{"id":id,"char":"@"}}));
    }
    let document = json!({"type":"doc","content":[{"type":"paragraph","content":nodes}]});
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([RichEditor::new("body")
            .rich_content(content)
            .default(document.clone())
            .length(
                ids.iter()
                    .chain(ids.first())
                    .map(|id| id.len() + 1)
                    .sum::<usize>(),
            )]),
    );
    let response = app.get(PAGE).await;
    response.assert_inertia().equals(
        "page.schema.0.props.state.body.document",
        document.to_string(),
    );
    assert!(reads.lock().unwrap().is_empty());
    let mut forged = document.clone();
    forged["content"][0]["content"][0]["content"] = json!([{"type":"text","text":"Forged"}]);
    forged["content"][0]["content"][1]["attrs"]["label"] = json!("Fake");
    forged["content"][0]["content"][1]["marks"] = json!([{"type":"link","attrs":{"href":"/fake"}}]);
    app.post(METHODS)
        .json(common::submit(
            json!({"body":{"document":forged.to_string()}}),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().unwrap()["body"], document);
    assert_eq!(*reads.lock().unwrap(), [&ids[..100], &ids[100..]]);
}

#[laravel::test]
async fn replacements_are_lazy_cached_and_trusted_only_when_marked_as_application_html() {
    for content in [
        RichContent::new(),
        RichContent::new().plugins([CitationPlugin]),
    ] {
        let calls = Arc::new(AtomicUsize::new(0));
        let renders = calls.clone();
        let content = content
            .merge_tags([
                (
                    "name",
                    MergeTagValue::from(move || {
                        renders.fetch_add(1, Ordering::Relaxed);
                        "<Ada & Co>"
                    }),
                ),
                (
                    "badge",
                    HtmlString::new(r#"<strong style="color: teal">Editor</strong>"#).into(),
                ),
                (
                    "unused",
                    MergeTagValue::from(|| -> String { panic!("unused tag") }),
                ),
            ])
            .mentions([MentionProvider::new("@").items([(0, "Lin")])]);
        let tag = json!({"type":"mergeTag","attrs":{"id":"name"}});
        let input = json!({"type":"doc","content":[{"type":"paragraph","content":[tag,
            {"type":"rawHtmlMergeTag","attrs":{"id":"badge"},"html":"<img src=bad>"},tag,
            {"type":"mention","attrs":{"id":0,"href":"/forged","label":"Fake"}}
        ]}]});
        let submitted = Submitted::default();
        let app = common::form_app(
            submitted.form().schema([
                RichEditor::new("html")
                    .rich_content(&content)
                    .required(true),
                RichEditor::new("json").rich_content(&content).json(true),
            ]),
        );
        let state = json!({"document": input.to_string()});
        app.post(METHODS)
            .json(common::submit(json!({"html":state,"json":state})))
            .await
            .assert_submitted();
        let saved = submitted.get().unwrap();
        let html = saved["html"].as_str().unwrap();
        assert_eq!(
            html,
            r#"<p><span data-type="mergeTag" data-id="name"></span><span data-type="mergeTag" data-id="badge"></span><span data-type="mergeTag" data-id="name"></span><span data-type="mention" data-id="0" data-char="@"></span></p>"#
        );
        assert_eq!(saved["json"], RichContentRenderer::new(html).to_array());
        assert_eq!(calls.load(Ordering::Relaxed), 0);
        let renderer = content.renderer(html);
        let name = r#"<span data-type="mergeTag" data-id="name">&lt;Ada &amp; Co&gt;</span>"#;
        assert_eq!(
            renderer.to_html(),
            format!(
                r#"<p>{name}<strong style="color: teal">Editor</strong>{name}<span data-type="mention" data-id="0" data-char="@">@Lin</span></p>"#
            )
        );
        assert_eq!(renderer.to_text(), "<Ada & Co>Editor<Ada & Co>@Lin");
        assert_eq!(
            renderer.to_array()["content"][0]["content"][1]["html"],
            r#"<strong style="color: teal">Editor</strong>"#
        );
        assert_eq!(calls.load(Ordering::Relaxed), 1);
        let disabled = renderer.merge_tags(Vec::<(&str, &str)>::new()).mentions([]);
        assert_eq!(disabled.to_text(), "@0");
        assert_eq!(
            disabled.without_merge_tags().without_mentions().to_text(),
            "<Ada & Co>Editor<Ada & Co>@Lin"
        );
    }
}

#[laravel::test]
async fn contextual_rendering_only_links_resolved_mentions_once_per_exact_id() {
    let links = Arc::new(Mutex::new(Vec::new()));
    let calls = links.clone();
    let people = MentionProvider::new("@")
        .get_labels_using(|_, ids| async move {
            assert_eq!(ids, ["0", "01", "1"]);
            Ok([("0", "<Ada>"), ("01", "Lin"), ("outside", "Unused")])
        })
        .url(move |_, id, label| {
            calls.lock().unwrap().push((id.clone(), label));
            async move {
                Ok(if id == "01" {
                    "javascript:bad".to_owned()
                } else {
                    format!("/people/{id}")
                })
            }
        });
    let content =
        RichContent::new().mentions([people, MentionProvider::new("#").items([(0, "News")])]);
    let mut html = String::new();
    for (trigger, id) in [
        ("@", "0"),
        ("#", "0"),
        ("@", "01"),
        ("@", "0"),
        ("@", "1"),
        ("!", "0"),
    ] {
        write!(
            html,
            r#"<a href="/fake" data-type="mention" data-id="{id}" data-char="{trigger}">Fake</a>"#
        )
        .unwrap();
    }
    let renderer = content.renderer(html);
    assert_eq!(renderer.to_text(), "@0#News@01@0@1!0");
    let app =
        common::form_app(
            Form::new("settings").schema([TextInput::new("preview").helper_text(
                move |context: Context| {
                    let renderer = renderer.clone();
                    async move {
                        assert_eq!(
                            renderer.to_text_with_context(&context).await?,
                            "@<Ada>#News@Lin@<Ada>@1!0"
                        );
                        renderer.to_html_with_context(&context).await
                    }
                },
            )]),
        );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let html = page
        .prop("page.schema.0.schema.0.props.helperText")
        .unwrap()
        .as_str()
        .unwrap();
    assert_eq!(
        html.matches(r#"href="/people/0">@&lt;Ada&gt;</a>"#).count(),
        2
    );
    for expected in [">@Lin</span>", ">!0</span>", ">@1</span>"] {
        assert!(html.contains(expected));
    }
    assert!(!html.contains("fake") && !html.contains("Fake") && !html.contains("javascript:"));
    assert_eq!(
        *links.lock().unwrap(),
        [
            ("0".to_owned(), "<Ada>".to_owned()),
            ("01".to_owned(), "Lin".to_owned())
        ]
    );
}

fn png() -> Vec<u8> {
    let mut bytes = Cursor::new(Vec::new());
    DynamicImage::new_rgb8(1, 1)
        .write_to(&mut bytes, ImageFormat::Png)
        .unwrap();
    bytes.into_inner()
}

fn photos() -> Upload {
    Upload::new("images")
        .scope_using(|context| async move {
            Ok(context.request().header("x-member").map(str::to_owned))
        })
        .directory("images")
        .accepted_file_types(["image/png", "application/pdf"])
        .resolve_existing_using(|context, reference| async move {
            Ok((context.upload_scope() == Some("1") && reference == "7")
                .then(|| "images/photo.png".to_owned()))
        })
        .preview_url_using(
            |_, file| async move { Ok(Some(format!("/preview/{}", file.reference))) },
        )
}

#[test]
fn inline_images_keep_only_exact_ids_alt_text_and_bounded_widths_on_import() {
    let html = r#"<div><img data-id="0" src="/fake" style="width:90px"><blockquote><img data-id="a&amp;b" alt="&lt;Map&gt; &amp; &quot;key&quot;" width="640" height="480" onerror="attack()"></blockquote></div>"#;
    let document = json!({"type":"doc", "content":[
        {"type":"paragraph", "content":[{"type":"image", "attrs":{"id":"0", "alt":""}}]},
        {"type":"blockquote", "content":[{"type":"paragraph", "content":[{"type":"image", "attrs":{"id":"a&b", "alt":"<Map> & \"key\"", "width":640}}]}]}
    ]});
    let mut input = document.clone();
    input["content"][0]["content"][0]["attrs"] =
        json!({"id":"0", "src":"/fake", "path":"private.png", "height":22});
    input["content"][0]["content"][0]["content"] = json!([{"type":"text", "text":"hidden"}]);
    for value in [html.into(), json!({"document":input.to_string()}), input] {
        let renderer = RichContentRenderer::new(value);
        assert_eq!(renderer.to_array(), document);
        assert_eq!(renderer.to_text(), "\n<Map> & \"key\"");
        assert_eq!(
            renderer.to_html(),
            "<p></p><blockquote><p>&lt;Map&gt; &amp; &quot;key&quot;</p></blockquote>"
        );
    }
    for id in [
        Value::Null,
        json!([]),
        json!(1),
        json!(false),
        json!(""),
        json!(" "),
        json!(" photo"),
        json!("photo\n"),
        json!("ph\0oto"),
        json!("ph\u{feff}oto"),
    ] {
        let renderer = RichContentRenderer::new(
            json!({"type":"doc", "content":[{"type":"image","attrs":{"id":id,"alt":"ignored"}}]}),
        );
        assert_eq!(renderer.to_array()["content"], json!([]));
    }
    let invalid = r#"A<img src="/fake">B<ul><img data-id=""></ul><img data-id="ph&#0;oto"><p>X<img data-id="nested">Y</p>"#;
    assert_eq!(
        RichContentRenderer::new(invalid).to_html(),
        "<p>AB</p><p>XY</p>"
    );
    let alt = "🌼".repeat(1000);
    let images = RichContentRenderer::new(format!(r#"<img data-id="a" alt="{alt}extra" width="1"><img data-id="b" width="10000"><img data-id="c" width="10px">"#)).to_array();
    let images = &images["content"][0]["content"];
    assert_eq!(images[0]["attrs"], json!({"id":"a", "alt":alt, "width":1}));
    assert_eq!(images[1]["attrs"]["width"], 10000);
    assert!(images[2]["attrs"].get("width").is_none());
    for width in [
        json!(0),
        json!(-1),
        json!(10001),
        json!(1.5),
        json!("20"),
        json!([100]),
    ] {
        let renderer = RichContentRenderer::new(
            json!({"type":"doc", "content":[{"type":"image","attrs":{"id":"a","alt":[],"width":width}}]}),
        );
        assert_eq!(
            renderer.to_array()["content"][0]["content"][0]["attrs"],
            json!({"id":"a", "alt":""})
        );
    }
}

#[test]
fn images_keep_safe_marks_in_text_but_are_not_allowed_in_code_blocks() {
    let image = json!({"type":"image", "attrs":{"id":"7", "alt":"Tree"}, "marks":[
        {"type":"bold"}, {"type":"link","attrs":{"href":"javascript:attack()"}}
    ]});
    let renderer = RichContentRenderer::new(json!({"type":"doc", "content":[
        {"type":"paragraph", "content":[{"type":"text","text":"A"},image,{"type":"text","text":"B"}]},
        {"type":"codeBlock", "content":[image,{"type":"text","text":"C"}]}
    ]}));
    assert_eq!(
        renderer.to_html(),
        "<p>A<strong>Tree</strong>B</p><pre><code>C</code></pre>"
    );
    assert_eq!(renderer.to_text(), "ATreeB\nC");
    let html = r#"<p>A<strong><img data-id="7" alt="Tree"></strong>B</p><pre><img data-id="7" alt="Tree">C</pre>"#;
    assert_eq!(
        RichContentRenderer::new(html).to_array(),
        renderer.to_array()
    );
}

#[laravel::test]
async fn repeated_temporary_images_are_saved_once_after_validation_in_both_storage_formats() {
    for as_json in [true, false] {
        let submitted = Submitted::default();
        let editor = RichEditor::new("body")
            .rich_content(RichContent::new().upload(photos()))
            .json(as_json)
            .required(true)
            .resizable_images(true)
            .save_uploaded_file_attachment_using(|context, reference| async move {
                if let Some(id) = context.request().header("x-invalid") {
                    return Ok(id.to_owned());
                }
                context.current_upload()?.store(&reference).await?;
                Ok("7&x".to_owned())
            });
        let app = common::form_app(
            submitted
                .form()
                .schema((editor, TextInput::new("title").required(true))),
        );
        app.scope(async || {
            let disk = storage::fake("local").unwrap();
            let upload = |bytes| app.post(METHODS).header("x-member", "1").header("x-filament-upload", "upload")
                .form([("component", "settings.body")]).attach("file", Attachment::from_data(bytes, "photo.png"));
            upload(b"%PDF-1.5".to_vec()).await.assert_status(422);
            let response = upload(png()).await;
            let reference = &response.assert_status(201).json()["reference"];
            let image = json!({"type":"image", "attrs":{"id":reference, "alt":"Tree", "width":310, "src":"/fake"}});
            let text = format!("Oak\t{}", reference.as_str().unwrap());
            let paragraph = json!({"type":"paragraph","content":[{"type":"text","text":text}]});
            let body = json!({"document":json!({"type":"doc","content":[paragraph,image,{"type":"blockquote","content":[{"type":"paragraph","content":[image]}]}]}).to_string()});
            let request = common::submit(json!({"body":body,"title":"Forest"}));
            app.post(METHODS).header("x-member", "2").json(&request).await.assert_errors(&["body"]);
            app.post(METHODS).header("x-member", "1").json(common::submit(json!({"body":body}))).await.assert_errors(&["title"]);
            assert!(disk.all_files("images").try_next().await.unwrap().is_none());
            for invalid in ["tmp:bad", "stage:bad", "bad id "] {
                app.post(METHODS).header("x-member", "1").header("x-invalid", invalid).json(&request).await.assert_status(500);
            }
            assert!(submitted.get().is_none());
            app.post(METHODS).header("x-member", "1").json(&request).await.assert_submitted();
            assert_eq!(disk.all_files("images").try_collect::<Vec<_>>().await.unwrap().len(), 1);
            let image = json!({"type":"paragraph", "content":[{"type":"image", "attrs":{"id":"7&x", "alt":"Tree", "width":310}}]});
            let expected = if as_json {
                json!({"type":"doc","content":[paragraph,image,{"type":"blockquote","content":[image]}]})
            } else {
                json!(format!(r#"<p>{text}</p><p><img data-id="7&amp;x" alt="Tree" width="310"></p><blockquote><p><img data-id="7&amp;x" alt="Tree" width="310"></p></blockquote>"#))
            };
            assert_eq!(submitted.get().unwrap()["body"], expected);
        }).await;
    }
}

#[laravel::test]
async fn filled_ids_are_reauthorized_for_metadata_display_and_submission_even_without_new_uploads()
{
    let content = RichContent::new().upload(photos());
    let stored = r#"<img data-id="7" src="/forged" alt="Forest">"#;
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            RichEditor::new("body")
                .rich_content(&content)
                .default(stored)
                .file_attachments(false)
                .save_uploaded_file_attachment_using(|_, _| async {
                    panic!("existing image saved")
                }),
            TextEntry::new("saved").rich_content(content).state(stored),
        )),
    );
    app.scope(async || {
        storage::fake("local")
            .unwrap()
            .put("images/photo.png", png())
            .await
            .unwrap();
        let response = app
            .get(PAGE)
            .header("x-member", "1")
            .header("x-inertia", "true")
            .await;
        let form = &response.assert_ok().json()["props"]["page"]["schema"][0];
        let props = &form["schema"][0]["props"];
        assert_eq!(props["toolbarButtons"][4], json!(["table"]));
        assert_eq!(props["fileAttachments"]["enabled"], false);
        assert_eq!(
            props["fileAttachments"]["acceptedFileTypes"],
            json!(["image/png"])
        );
        assert!(props["fileAttachments"].get("previews").is_none());
        let state = &form["props"]["state"];
        assert_eq!(state["body"], raw(r#"<img data-id="7" alt="Forest">"#));
        assert_eq!(
            form["schema"][1]["props"]["items"][0]["text"],
            json!({"html":r#"<p><img src="/preview/7" alt="Forest"></p>"#, "plain":""})
        );
        app.post(METHODS)
            .header("x-member", "1")
            .header("x-filament-upload", "upload")
            .form([("component", "settings.body")])
            .attach("file", Attachment::from_data(png(), "photo.png"))
            .await
            .assert_status(403);
        let metadata = |member, reference| {
            app.post(METHODS)
                .header("x-member", member)
                .header("x-filament-upload", "metadata")
                .json(json!({"component":"settings.body", "reference":reference}))
        };
        metadata("1", "7")
            .await
            .assert_ok()
            .assert_json_path("previewUrl", "/preview/7");
        metadata("1", "images/photo.png").await.assert_status(404);
        metadata("2", "7").await.assert_status(404);
        app.post(METHODS)
            .header("x-member", "1")
            .json(common::submit(state.clone()))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get().unwrap()["body"],
            r#"<p><img data-id="7" alt="Forest"></p>"#
        );
        app.get(PAGE)
            .header("x-member", "2")
            .await
            .assert_inertia()
            .equals(
                "page.schema.0.schema.1.props.items.0.text",
                json!({"html":"<p>Forest</p>", "plain":"Forest"}),
            );
        app.post(METHODS)
            .header("x-member", "2")
            .json(common::submit(state.clone()))
            .await
            .assert_errors(&["body"]);
    })
    .await;
}

#[laravel::test]
async fn modal_drafts_preview_each_distinct_permitted_permanent_image_once() {
    let calls = Arc::new(AtomicUsize::new(0));
    let count = calls.clone();
    let policy = photos().resolve_existing_using(move |context, id| {
        count.fetch_add(1, Ordering::Relaxed);
        async move {
            Ok((context.upload_scope() == Some("1") && id == "7")
                .then(|| "images/photo.png".to_owned()))
        }
    });
    let content = RichContent::new().merge_tags([("name", || -> String {
        panic!("modal preview evaluated a merge tag")
    })]);
    let editor = RichEditor::new("body").rich_content(content).upload(policy)
        .save_uploaded_file_attachment_using(|_, _| async { panic!("modal upload") })
        .file_attachments(|_: Context| async { panic!("modal upload permission") })
        .default(r#"<span data-type="mergeTag" data-id="name"></span><img data-id="7"><img data-id="7"><img data-id="8"><img data-id="8"><img data-id="tmp:expired">"#);
    let draft = Action::new("draft").schema([Form::new("post").schema([editor])]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([draft])])]);
    app.scope(async || {
        storage::fake("local").unwrap().put("images/photo.png", png()).await.unwrap();
        let prepare = |member| app.post(METHODS).header("x-member", member).json(json!({"component":"draft", "method":"prepareSurface", "arguments":{"surface":"modal"}}));
        let response = prepare("1").await;
        let props = &response.assert_ok().json()["result"]["schema"][0]["schema"][0]["props"];
        assert_eq!(props["toolbarButtons"][4], json!(["table", "attachFiles", "mergeTags"]));
        let attachments = &props["fileAttachments"];
        assert_eq!(attachments["previews"], json!({"7":"/preview/7"}));
        assert_eq!(attachments["enabled"], false);
        assert_eq!(calls.load(Ordering::Relaxed), 2);
        prepare("2").await.assert_ok().assert_json_missing_path("result.schema.0.schema.0.props.fileAttachments.previews");
        assert_eq!(calls.load(Ordering::Relaxed), 4);
    }).await;
}

struct HeroBlock;

impl RichContentCustomBlock for HeroBlock {
    fn id(&self) -> &'static str {
        "hero"
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action
            .authorize(|context: Context| async move { Ok(context.get("format") != "restricted") })
            .disabled(state("format").is("disabled"))
            .hidden(state("format").is("hidden"))
            .schema([TextInput::new("heading").required(true)])
    }

    fn to_preview_html(&self, config: &Value) -> Option<String> {
        self.to_html(config, &json!({}))
    }

    fn should_apply_prose_styling_to_preview(&self, config: &Value) -> bool {
        config["prose"] == true
    }

    fn to_html(&self, config: &Value, data: &Value) -> Option<String> {
        let heading = escape(config["heading"].as_str().unwrap_or_default());
        let prefix = escape(data["prefix"].as_str().unwrap_or_default());
        Some(format!(
            r#"<section class="hero"><h2>{prefix}{heading}</h2></section>"#
        ))
    }
}

struct PageBreak;

impl RichContentCustomBlock for PageBreak {
    fn id(&self) -> &'static str {
        "page-break"
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action.requires_confirmation(state("format").is("print"))
    }

    fn preview_label(&self, _: &Value) -> String {
        "Next page".to_owned()
    }
}

#[laravel::test]
async fn only_confirmation_dialogs_suppress_editing_and_the_condition_is_rechecked() {
    struct EmptyForm;

    impl RichContentCustomBlock for EmptyForm {
        fn id(&self) -> &'static str {
            "empty"
        }

        fn configure_editor_action(&self, action: Action) -> Action {
            action
                .requires_confirmation(false)
                .schema(Schema::default())
        }
    }

    let app = common::form_app(Form::new("post").schema((
        TextInput::new("format").default("print"),
        RichEditor::new("body").custom_blocks([CustomBlock::from(PageBreak), EmptyForm.into()]),
    )));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let items = page
        .prop("page.schema.0.schema.1.props.customBlocks.0.blocks")
        .unwrap();
    assert_eq!(items[0]["confirmationOnly"], true);
    assert!(items[1].get("confirmationOnly").is_none());
    for (item, mode) in [(&items[0], "insert"), (&items[1], "edit")] {
        let name = item["action"].as_str().unwrap();
        let open = json!({"surface":name, "key":name, "mount":{"mode":mode, "config":{}}});
        let mut apply = open.clone();
        apply["request"] = json!({"component":"form","method":"submit","arguments":{},"state":{}});
        for (method, arguments) in [("prepareSurface", open), ("applySurface", apply)] {
            for format in ["print", "web"] {
                let response = app
                    .post(METHODS)
                    .json(common::call(
                        "post.body",
                        method,
                        arguments.clone(),
                        json!({"format":format}),
                    ))
                    .await;
                if mode == "insert" && format == "web" {
                    response.assert_status(404);
                } else if method == "prepareSurface" {
                    response.assert_ok().assert_json_path(
                        "result.submitActionLabel",
                        if mode == "insert" { "Insert" } else { "Save" },
                    );
                } else {
                    response
                        .assert_ok()
                        .assert_json_path("result.result", json!({}));
                }
            }
        }
    }
}

#[laravel::test]
async fn the_picker_groups_blocks_without_loading_display_data_or_opening_a_form_for_every_block() {
    let content = RichContent::new().custom_blocks([
        HeroBlock
            .group("Layout")
            .data(|| panic!("render data reached editor")),
        PageBreak.into(),
    ]);
    let editor = RichEditor::new("body")
        .rich_content(&content)
        .custom_blocks(|context: Context| async move {
            Ok((context.get("format") != "landing").then(Vec::<HeroBlock>::new))
        })
        .active_panel("customBlocks")
        .without_active_panel()
        .searchable_custom_blocks(true)
        .searchable_custom_blocks(false)
        .custom_blocks_grid(|_: Context| async { Ok(true) })
        .sticky_panels(state("format").is("landing"))
        .minimal_custom_block_controls(true);
    let app = common::form_app(
        Form::new("post").schema((
            TextInput::new("format").default("landing"),
            editor,
            RichEditor::new("other")
                .rich_content(&content)
                .custom_blocks(Vec::<CustomBlock>::new()),
            RichEditor::new("restored")
                .custom_blocks([PageBreak])
                .without_custom_blocks()
                .rich_content(&content),
        )),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let field = page.prop("page.schema.0.schema.1").unwrap();
    let props = &field["props"];
    assert_eq!(props["toolbarButtons"][4], json!(["table", "customBlocks"]));
    assert_eq!(
        props["customBlocks"][0],
        json!({"label":"", "blocks":[{"id":"page-break","label":"Page Break","icon":null}]})
    );
    assert_eq!(props["customBlocks"][1]["label"], "Layout");
    assert_eq!(
        props["customBlocks"][1]["blocks"][0]["action"],
        "customBlock_6865726f"
    );
    assert!(props["activePanel"].is_null());
    assert_eq!(props["stickyPanels"], true);
    assert_eq!(props["customBlocksGrid"], true);
    assert_eq!(props["minimalCustomBlockControls"], true);
    assert_eq!(props["searchableCustomBlocks"], false);
    assert!(
        field["surfaces"]
            .get("customBlock_706167652d627265616b")
            .is_none()
    );
    assert!(
        page.prop("page.schema.0.schema.2.props.customBlocks")
            .is_none()
    );
    page.equals(
        "page.schema.0.schema.3.props.customBlocks.1.label",
        "Layout",
    );
    for (format, expected) in [
        (
            "landing",
            json!([
                {"key":1,"label":"Next page","preview":null,"shouldApplyProseStylingToPreview":false},
                {"key":2,"label":"Hero","preview":"<section class=\"hero\"><h2>&lt;b&gt;Title&lt;/b&gt;</h2></section>","shouldApplyProseStylingToPreview":true}
            ]),
        ),
        ("essay", json!([])),
    ] {
        app.post(METHODS).json(common::call("post.body", "getCustomBlockPreviewsForJs", json!({"customBlocks":[
            {"key":0,"id":"missing"}, {"key":1,"id":"page-break"}, {"key":2,"id":"hero","config":{"heading":"<b>Title</b>", "prose":true}, "preview":"forged"}
        ]}),json!({"format":format}))).await.assert_ok().assert_json_path("result", expected);
    }
    let items = vec![json!({"key":1,"id":"hero"}); 101];
    app.post(METHODS)
        .json(common::call(
            "post.body",
            "getCustomBlockPreviewsForJs",
            json!({"customBlocks":items}),
            json!({"format":"landing"}),
        ))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn block_availability_is_checked_on_each_preview_open_and_apply() {
    let editor = RichEditor::new("body").custom_blocks(|context: Context| async move {
        Ok(if context.get("format") == "essay" {
            vec![]
        } else {
            vec![HeroBlock]
        })
    });
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([
            Form::new("post").schema((TextInput::new("format").default("restricted"), editor))
        ])])]);
    let response = app.get(PAGE).await;
    assert!(
        response
            .assert_inertia()
            .prop("page.schema.0.schema.1.props.customBlocks")
            .is_none()
    );
    let open = json!({"surface":"customBlock_6865726f","key":"customBlock_6865726f","mount":{"mode":"edit", "config":{"heading":"Old"}}});
    let mut apply = open.clone();
    apply["request"] =
        json!({"component":"form","method":"submit","arguments":{},"state":{"heading":"New"}});
    app.post(METHODS)
        .header("X-Locale", "ar")
        .json(common::call(
            "post.body",
            "prepareSurface",
            open.clone(),
            json!({"format":"landing"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.submitActionLabel", "حفظ")
        .assert_json_path("result.schema.0.props.state.heading", "Old");
    for format in ["essay", "disabled", "restricted", "hidden"] {
        let state = json!({"format":format});
        app.post(METHODS)
            .json(common::call(
                "post.body",
                "getCustomBlockPreviewsForJs",
                json!({"customBlocks":[{"id":"hero","key":1}]}),
                state.clone(),
            ))
            .await
            .assert_ok()
            .assert_json_path("result", json!([]));
        for (method, arguments) in [("prepareSurface", &open), ("applySurface", &apply)] {
            app.post(METHODS)
                .json(common::call(
                    "post.body",
                    method,
                    arguments.clone(),
                    state.clone(),
                ))
                .await
                .assert_status(404);
        }
    }
    apply["request"]["state"]["heading"] = json!("");
    let response = app
        .post(METHODS)
        .json(common::call(
            "post.body",
            "applySurface",
            apply,
            json!({"format":"landing"}),
        ))
        .await;
    let result = &response.assert_ok().json()["result"];
    assert!(result["errors"]["heading"].is_string());
    assert!(result["result"].is_null());
}

#[laravel::test]
async fn unavailable_blocks_can_move_or_disappear_but_not_change_or_multiply() {
    let html = r#"<div data-type="customBlock" data-id="hero" data-config='{"options":{"colors":["red","blue"],"size":2.0}}'></div>"#;
    let stored = format!("{html}<blockquote>{html}</blockquote>");
    let block = json!({"type":"customBlock","attrs":{"id":"hero","config":{"options":{"size":2,"colors":["red","blue"]}}}});
    let moved = json!({"type":"blockquote","content":[block,block]});
    let mut changed = block.clone();
    changed["attrs"]["config"]["options"]["colors"] = json!(["blue", "red"]);
    let mut resized = block.clone();
    resized["attrs"]["config"]["options"]["size"] = json!(3);
    let mut renamed = block.clone();
    renamed["attrs"]["id"] = json!("other");
    for as_json in [false, true] {
        let initial = if as_json {
            RichContentRenderer::new(stored.clone()).to_array()
        } else {
            json!(stored)
        };
        let editor = RichEditor::new("body")
            .json(as_json)
            .default(initial)
            .custom_blocks(|context: Context| async move {
                Ok(if context.get("format") == "essay" {
                    vec![]
                } else {
                    vec![HeroBlock]
                })
            });
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().schema((TextInput::new("format"), editor)));
        let submit = |format: &str, content: Value| {
            let document = json!({"type":"doc","content":content});
            app.post(METHODS).json(common::submit(
                json!({"format":format,"body":{"document":document.to_string()}}),
            ))
        };
        for format in ["restricted", "disabled", "hidden", "essay"] {
            submit(format, json!([moved, block]))
                .await
                .assert_errors(&["body"]);
            submit(format, json!([changed]))
                .await
                .assert_errors(&["body"]);
        }
        submit("restricted", json!([resized]))
            .await
            .assert_errors(&["body"]);
        submit("landing", json!([renamed]))
            .await
            .assert_errors(&["body"]);
        assert!(submitted.get().is_none());
        submit("restricted", json!([moved]))
            .await
            .assert_submitted();
        submit("essay", json!([block])).await.assert_submitted();
        submit("disabled", json!([])).await.assert_submitted();
        submit("landing", json!([changed, moved]))
            .await
            .assert_submitted();
    }
}

#[laravel::test]
async fn the_server_compares_large_integer_ids_in_archived_blocks_exactly() {
    let html = r#"<div data-type="customBlock" data-id="archived" data-config='{"items":[{"id":9007199254740993}]}'></div>"#;
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([RichEditor::new("body").default(html)]),
    );
    let submit = |id: u64| {
        let document = json!({"type":"doc","content":[{"type":"customBlock","attrs":{
            "id":"archived","config":{"items":[{"id":id}]}
        }}]});
        app.post(METHODS).json(common::submit(
            json!({"body":{"document":document.to_string()}}),
        ))
    };
    submit(9_007_199_254_740_992).await.assert_errors(&["body"]);
    submit(9_007_199_254_740_993).await.assert_submitted();
}

#[laravel::test]
async fn submitting_repeated_blocks_checks_their_action_once_per_id() {
    struct QuoteBlock(Arc<AtomicUsize>);

    impl RichContentCustomBlock for QuoteBlock {
        fn id(&self) -> &'static str {
            "quote_block"
        }

        fn configure_editor_action(&self, action: Action) -> Action {
            let calls = self.0.clone();
            action.authorize(move |context: Context| {
                if context.get("format") == "article" {
                    calls.fetch_add(1, Ordering::Relaxed);
                }
                async { Ok(true) }
            })
        }
    }

    let calls = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("format"),
        RichEditor::new("body").custom_blocks([QuoteBlock(calls.clone())]),
    )));
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.props.customBlocks.0.blocks.0.label",
        "Quote Block",
    );
    let body = raw(&r#"<div data-type="customBlock" data-id="quote_block"></div>"#.repeat(20));
    app.post(METHODS)
        .json(common::submit(json!({"format":"article","body":body})))
        .await
        .assert_submitted();
    assert_eq!(calls.load(Ordering::Relaxed), 1);
}

#[laravel::test]
async fn only_the_same_fields_server_fill_can_authorize_an_unregistered_block() {
    let html = r#"<div data-type="customBlock" data-id="legacy"></div>"#;
    let form = Submitted::default()
        .form()
        .fill_using(move |_| async move { Ok(json!({"body":html})) })
        .schema([
            RichEditor::new("body"),
            RichEditor::new("summary").live(true),
        ]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);
    let state = json!({"body":null,"summary":raw(html)});
    app.post(METHODS)
        .json(common::update("summary", &state))
        .await
        .assert_ok();
    app.post(METHODS)
        .header("X-Locale", "ar")
        .json(common::submit(state))
        .await
        .assert_errors(&["summary"])
        .assert_json_path("errors.summary", "لا يمكنك إضافة هذه الكتلة أو تعديلها.");
    app.post(METHODS)
        .json(common::submit(json!({"body":raw(html)})))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn new_repeater_items_only_trust_fixed_defaults_from_a_fixed_schema() {
    for html in [
        r#"<div data-type="customBlock" data-id="archived"></div>"#,
        r#"<span data-type="mention" data-id="archived" data-char="@"></span>"#,
    ] {
        let items = Repeater::new("items").default_items(0_usize).schema((
            TextInput::new("mode"),
            RichEditor::new("fixed").default(html),
            RichEditor::new("dynamic").default(when(state("mode").is("legacy"), html, "")),
            Section::new("Template").schema(move |context: Context| async move {
                let default = if context.get("mode") == "legacy" {
                    html
                } else {
                    ""
                };
                Ok([RichEditor::new("template").default(default)])
            }),
        ));
        let app = common::form_app(Submitted::default().form().schema([items]));
        let value = raw(html);
        app.post(METHODS)
            .json(common::submit(json!({
                "items":["new"], "items.new.mode":"legacy", "items.new.fixed":value,
                "items.new.dynamic":value, "items.new.template":value
            })))
            .await
            .assert_errors(&["items.new.dynamic", "items.new.template"])
            .assert_no_errors(&["items.new.fixed"]);
    }
}

#[laravel::test]
async fn action_forms_trust_server_fills_and_defaults_but_not_mount_arguments() {
    let html = r#"<div data-type="customBlock" data-id="legacy"></div>"#;
    let action = |name, editor| {
        Action::new(name)
            .schema([editor])
            .action(Method::write(|_, data: Value| async move { Ok(data) }))
    };
    let app = common::form_app(
        Form::new("settings").schema((
            action("server", RichEditor::new("body"))
                .fill_form(move |_: Context| async move { Ok(json!({"body":html})) }),
            action("defaults", RichEditor::new("body").default(html)),
            action("browser", RichEditor::new("body")).fill_form_from_argument("config"),
            action("binding", RichEditor::new("body")).fill_form([("body", html)]),
        )),
    );
    let apply = |component, mount: Value| {
        common::call(
            component,
            "applySurface",
            json!({
                "surface":"modal", "key":"modal", "mount":mount,
                "request":{"component":"form","method":"submit","arguments":{},"state":{"body":raw(html)}}
            }),
            json!({}),
        )
    };
    for component in ["settings.server", "settings.defaults"] {
        let response = app.post(METHODS).json(apply(component, json!({}))).await;
        assert!(response.assert_ok().json()["result"]["result"]["body"].is_string());
    }
    app.post(METHODS)
        .json(apply("settings.browser", json!({"config":{"body":html}})))
        .await
        .assert_ok()
        .assert_json_path("result.errors.body", "You can't add or change this block.");
    app.post(METHODS)
        .json(apply("settings.binding", json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.errors.body", "You can't add or change this block.");
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test tries each kind of opening argument"
)]
async fn opening_arguments_cannot_select_existing_blocks_or_mentions_in_an_action_form() {
    for html in [
        r#"<div data-type="customBlock" data-id="archived"></div>"#,
        r#"<span data-type="mention" data-id="archived" data-char="@"></span>"#,
    ] {
        let selected = move |context: &Context| {
            if context.arguments().get("mode") == Some(&json!("legacy")) {
                json!(html)
            } else {
                Value::Null
            }
        };
        let fields = |default: Value| {
            (
                RichEditor::new("body").default(default.clone()),
                Repeater::new("items")
                    .default(|_: Context| async { Ok(json!([])) })
                    .schema([RichEditor::new("body").default(default)]),
            )
        };
        let schema = move |context: Context| async move { Ok(fields(selected(&context))) };
        let save = Method::write(|_, data: Value| async move { Ok(data) });
        let app = common::form_app(
            Form::new("settings").schema((
                TextInput::new("template"),
                Section::new("Templates").key("templates").schema({
                    let save = save.clone();
                    move |context: Context| {
                        let save = save.clone();
                        async move {
                            let default = if context.get("template") == "legacy" {
                                json!(html)
                            } else {
                                Value::Null
                            };
                            Ok([Action::new("nested").schema(fields(default)).action(save)])
                        }
                    }
                }),
                Action::new("dynamic").schema(schema).action(save.clone()),
                Action::new("fixed")
                    .schema(fields(json!(html)))
                    .action(save.clone()),
                Action::new("filled")
                    .schema(schema)
                    .fill_form(move |_: Context| async move { Ok(json!({"body":html})) })
                    .action(save.clone()),
                Action::new("transformed")
                    .schema([RichEditor::new("body")
                        .fill_using(move |context, _| async move { Ok(selected(&context)) })])
                    .fill_form(|_: Context| async { Ok(json!({"body":null})) })
                    .action(save.clone()),
                Action::new("callbacks")
                    .schema((
                        TextInput::new("mode").disabled(true).default(
                            |context: Context| async move {
                                Ok(context.arguments()["mode"].as_str().unwrap().to_owned())
                            },
                        ),
                        RichEditor::new("body")
                            .default(move |context: Context| async move { Ok(selected(&context)) }),
                        RichEditor::new("expression").default(when(
                            state("mode").is("legacy"),
                            html,
                            "",
                        )),
                        Repeater::new("items")
                            .default(move |context: Context| async move {
                                Ok(json!([{"body":selected(&context)}]))
                            })
                            .schema([RichEditor::new("body")]),
                    ))
                    .action(save),
            )),
        );
        let value = raw(html);
        let opening = app
            .post(METHODS)
            .json(common::call(
                "settings.callbacks",
                "prepareSurface",
                json!({"surface":"modal", "mount":{"mode":"legacy"}}),
                json!({}),
            ))
            .await;
        let state = &opening.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        assert_eq!(state["mode"], "legacy");
        for path in ["body", "expression", "items.0.body"] {
            assert_eq!(state[path]["document"], value["document"], "{path}");
        }
        let submit = |component, key: &str| {
            app.post(METHODS).json(common::call(
                component,
                "applySurface",
                json!({
                    "surface":"modal", "key":"modal", "mount":{"mode":"legacy"},
                    "request":common::call("form", "submit", json!({}), json!({
                        "body":value, "expression":value, "items":[key], (format!("items.{key}.body")):value
                    }))
                }),
                json!({"template":"legacy"}),
            ))
        };
        let fixed = submit("settings.fixed", "new").await;
        let result = &fixed.assert_ok().json()["result"]["result"];
        assert!(result["body"].is_string());
        assert!(result["items"][0]["body"].is_string());
        for component in ["settings.dynamic", "settings.templates.nested"] {
            let dynamic = submit(component, "new").await;
            let errors = &dynamic.assert_ok().json()["result"]["errors"];
            assert!(errors["body"].is_string(), "{component}: {errors}");
            assert!(
                errors["items.new.body"].is_string(),
                "{component}: {errors}"
            );
        }
        let filled = submit("settings.filled", "new").await;
        let errors = &filled.assert_ok().json()["result"]["errors"];
        assert!(errors.get("body").is_none());
        assert!(errors["items.new.body"].is_string());
        let transformed = submit("settings.transformed", "new").await;
        assert!(transformed.assert_ok().json()["result"]["errors"]["body"].is_string());
        let callbacks = submit("settings.callbacks", "0").await;
        let errors = &callbacks.assert_ok().json()["result"]["errors"];
        for path in ["body", "expression", "items.0.body"] {
            assert!(errors[path].is_string(), "{path}: {errors}");
        }
    }
}

#[laravel::test]
async fn revealing_an_editor_in_a_dialog_does_not_trust_a_dynamic_parent_default() {
    let html = r#"<div data-type="customBlock" data-id="archived"></div>"#;
    let form = Form::new("form").schema((
        TextInput::new("mode"),
        Section::new("Content").schema(|context: Context| async move {
            let field: Component = if context.get("mode") == "edit" {
                RichEditor::new("meta.body").into()
            } else {
                Hidden::new("meta")
                    .default(|context: Context| async move {
                        Ok(json!({"body":context.arguments()["body"]}))
                    })
                    .into()
            };
            Ok([field])
        }),
    ));
    let modal = Modal::new()
        .schema([form])
        .apply_using("form", |_, data: Value| async move { Ok(data) });
    let app = common::form_app(Form::new("settings").surface("edit", modal));
    let response = app.post(METHODS).json(common::call(
        "settings", "applySurface", json!({
            "surface":"edit", "key":"edit", "mount":{"body":html},
            "request": common::call("form", "submit", json!({}), json!({"mode":"edit", "meta.body":raw(html)}))
        }), json!({}),
    )).await;
    assert_eq!(
        response.assert_ok().json()["result"]["errors"]["meta.body"],
        "You can't add or change this block."
    );
}

#[laravel::test]
async fn the_builder_preview_defers_the_block_check_to_the_parent_form() {
    let html = r#"<div data-type="customBlock" data-id="legacy"></div>"#;
    let sections = Builder::new("sections")
        .block_previews(true)
        .block_previews_are_interactive(true)
        .blocks([Block::new("article")
            .preview("article")
            .schema((TextInput::new("title"), RichEditor::new("body")))]);
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(move |_| async move {
                Ok(json!({"sections":{"a":{"type":"article","data":{"body":html}}}}))
            })
            .schema([sections]),
    );
    let state = json!({"sections":["a"],"sections.a.type":"article","sections.a.data.title":"Old","sections.a.data.body":raw(html)});
    let edited = app.post(METHODS).json(common::call(
        "settings.sections.a.@editButton.button", "applySurface", json!({
            "surface":"modal", "key":"modal", "mount":{"identity":"article"},
            "request":{"component":"form","method":"submit","arguments":{},"state":{"title":"New","body":raw(html)}}
        }), state.clone(),
    )).await.assert_ok().json();
    assert_eq!(edited["state"]["sections.a.data.title"], "New", "{edited}");
    let state = common::holding(state, edited["state"].clone());
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    let forged = common::holding(state, json!({"sections.a.data.body":raw(&html.repeat(2))}));
    app.post(METHODS)
        .json(common::submit(forged))
        .await
        .assert_errors(&["sections.a.data.body"]);
}

#[laravel::test]
async fn blocks_store_only_settings_and_render_only_registered_application_markup() {
    let config =
        json!({"heading":"\"<em>Sale</em> & 夏", "links":[{"label":"Shop", "external":false}]});
    let document = json!({"type":"doc", "content":[{"type":"customBlock","attrs":{"id":"hero","config":config}}]});
    let mut input = document.clone();
    input["content"][0]["attrs"]["preview"] = json!("forged");
    input["content"][0]["content"] = json!([{"type":"text", "text":"forged"}]);
    input["content"]
        .as_array_mut()
        .unwrap()
        .push(json!({"type":"renderedCustomBlock","html":"<img src=forged>"}));
    for content in [
        RichContent::new(),
        RichContent::new().plugins([CitationPlugin]),
    ] {
        let calls = Arc::new(AtomicUsize::new(0));
        let renders = calls.clone();
        let content = content.custom_blocks([HeroBlock
            .data(move || {
                renders.fetch_add(1, Ordering::Relaxed);
                json!({"prefix":"Offer: "})
            })
            .group("Layout")]);
        let submitted = Submitted::default();
        let app = common::form_app(
            submitted.form().schema([
                RichEditor::new("html")
                    .required(true)
                    .rich_content(&content),
                RichEditor::new("json").json(true).rich_content(&content),
            ]),
        );
        let state = json!({"document":input.to_string()});
        app.post(METHODS)
            .json(common::submit(json!({"html":state,"json":state})))
            .await
            .assert_submitted();
        let values = submitted.get().unwrap();
        assert_eq!(values["json"], document);
        let html = values["html"].as_str().unwrap();
        assert!(html.contains("data-type=\"customBlock\""));
        assert!(!html.contains("Offer:") && !html.contains("<em>") && !html.contains("forged"));
        let renderer = content.renderer(html);
        assert_eq!(renderer.to_array(), document);
        assert_eq!(renderer.to_text(), "");
        assert_eq!(calls.load(Ordering::Relaxed), 0);
        let expected = r#"<section class="hero"><h2>Offer: &quot;&lt;em&gt;Sale&lt;/em&gt; &amp; 夏</h2></section>"#;
        assert_eq!(renderer.to_html(), expected);
        assert_eq!(calls.load(Ordering::Relaxed), 1);
        let disabled = renderer.custom_blocks(Vec::<HeroBlock>::new());
        assert_eq!(disabled.to_html(), "");
        assert_eq!(disabled.without_custom_blocks().to_html(), expected);
        let unknown = RichContentRenderer::new(html);
        assert_eq!(unknown.to_array(), document);
        assert_eq!(unknown.to_html(), "");
        assert_eq!(
            unknown
                .custom_blocks([HeroBlock.data(json!({"prefix":"Offer: "}))])
                .to_html(),
            expected
        );
    }
}

#[test]
#[should_panic(expected = "each custom block needs a unique, non-empty ID")]
fn shared_content_rejects_duplicate_block_registrations() {
    let _ = RichContent::new().custom_blocks([HeroBlock.group("A"), HeroBlock.group("B")]);
}

#[test]
#[should_panic(expected = "each custom block needs a unique, non-empty ID")]
fn standalone_renderers_reject_invalid_block_registrations() {
    struct InvalidBlock;

    impl RichContentCustomBlock for InvalidBlock {
        fn id(&self) -> &'static str {
            " \n"
        }
    }

    let _ = RichContentRenderer::new("").custom_blocks([InvalidBlock]);
}

#[test]
fn malformed_block_attributes_and_imported_previews_do_not_replace_surrounding_content() {
    let content = RichContent::new().custom_blocks([HeroBlock]);
    let html = concat!(
        "<p>First</p>",
        r#"<div data-type="customBlock" data-id="hero" data-config="invalid"><h2>Forged</h2></div>"#,
        r#"<div data-type="customBlock" data-id=" ">Bad</div>"#,
        r#"<div data-type="renderedCustomBlock"><b>Forged</b></div>"#,
        "<p>Last</p>",
    );
    assert_eq!(
        content.renderer(html).to_html(),
        r#"<p>First</p><section class="hero"><h2></h2></section><p>Last</p>"#
    );
}

#[test]
fn a_plugin_callout_can_contain_a_custom_block_but_a_paragraph_cannot() {
    let content = RichContent::new()
        .plugins([CitationPlugin])
        .custom_blocks([HeroBlock]);
    let hero = json!({"type":"customBlock", "attrs":{"id":"hero", "config":{"heading":"Sale"}}});
    let document = json!({"type":"doc", "content":[{"type":"callout", "content":[hero]}]});
    let html = r#"<figure><div data-type="customBlock" data-id="hero" data-config='{"heading":"Sale"}'></div></figure>"#;
    assert_eq!(content.renderer(html).to_array(), document);
    assert_eq!(
        content.renderer(document).to_html(),
        r#"<figure><section class="hero"><h2>Sale</h2></section></figure>"#
    );
    let paragraph = json!({"type":"doc", "content":[{"type":"paragraph", "content":[hero]}]});
    assert_eq!(content.renderer(paragraph).to_html(), "<p></p>");
}

#[derive(Debug)]
struct CitationPlugin;

impl RichContentPlugin for CitationPlugin {
    fn tiptap_js_extensions(&self) -> Vec<String> {
        vec!["citation".to_owned()]
    }

    fn tiptap_rust_extensions(&self) -> Vec<TipTapExtension> {
        vec![
            TipTapExtension::highlight(),
            TipTapExtension::node("callout", "figure"),
            TipTapExtension::node("customBlock", "div").render_html_using(|_, _| "forged".to_owned()),
            TipTapExtension::node("image", "img").render_html_using(|_, _| "<img src='/untrusted'>".to_owned()),
            TipTapExtension::mark("bold", "strong").attributes(["data-weight", "onclick"]),
            TipTapExtension::mark("link", "a").attributes(["href", "data-extra"]),
            TipTapExtension::mark("textColor", "span").attributes(["data-color", "data-extra"]),
            TipTapExtension::mark("keyboard", "kbd").render_html_using(|_, content| {
                format!("<kbd onclick='attack()'>{content}</kbd>")
            }),
            TipTapExtension::mark("citation", "cite").attributes(["data-ref", "title", "datetime"]),
            TipTapExtension::node("note", "aside")
                .attributes([
                    "data-kind", "title", "source", "data-color", "onclick", "style", "href",
                    "class", "constructor",
                ])
                .parse_html_using(|attributes| {
                    attributes.contains_key("data-kind").then(|| attributes.clone())
                }),
            TipTapExtension::node("metadata", "article").render_html_using(|_, _| {
                let text = "🙂".repeat(512);
                format!("<article data-ref='{text}' title='{text}x' data-extra='a\u{85}b' class='bad/class' data-color='red;position:fixed' style='display:none'></article>")
            }),
            TipTapExtension::node("raw", "section").render_html_using(|_, _| {
                "<script>attack()</script><a href='javascript:alert(1)'>Keep</a><img src=x onerror='attack()'>".to_owned()
            }),
        ]
    }

    fn editor_tools(&self) -> Vec<RichEditorTool> {
        vec![RichEditorTool::new("insertCitation").action("citation")]
    }

    fn editor_actions(&self) -> BTreeMap<String, Modal> {
        let citation = Modal::new()
            .heading("Citation")
            .schema([Form::new("source").schema([TextInput::new("author").required(true)])])
            .apply_using("source", |_, data: Value| async move { Ok(data) });
        BTreeMap::from([("citation".to_owned(), citation)])
    }

    fn enabled_toolbar_buttons(&self) -> Vec<ToolbarButton> {
        vec![["insertCitation", "h1", "h3"].into()]
    }

    fn disabled_toolbar_buttons(&self) -> Vec<String> {
        vec!["bold".to_owned()]
    }
}

#[laravel::test]
async fn image_urls_are_checked_after_processing_and_policy_errors_are_not_denials() {
    let policy = photos().preview_url_using(|context, _| async move {
        match context.request().header("x-preview") {
            Some("failure") => Err(laravel::Error::msg("preview unavailable")),
            url => Ok(url.map(str::to_owned)),
        }
    });
    let content = RichContent::new()
        .upload(policy)
        .plugins([CitationPlugin])
        .link_protocols(["mailto"]);
    let renderer = content
        .renderer(json!({"type":"doc", "content":[
            {"type":"raw"}, {"type":"image", "attrs":{"id":"original", "alt":"<photo>"}}
        ]}))
        .process_nodes_using(|node| {
            if node["type"] == "image" {
                node["attrs"] = json!({"id":"7", "alt":"<photo>", "src":"/forged", "width":40});
            }
        });
    assert_eq!(renderer.to_html(), "Keep<p>&lt;photo&gt;</p>");
    let app =
        common::form_app(
            Form::new("settings").schema([TextInput::new("title").helper_text(
                move |context: Context| {
                    let renderer = renderer.clone();
                    async move { renderer.to_html_with_context(&context).await }
                },
            )]),
        );
    app.scope(async || {
        storage::fake("local")
            .unwrap()
            .put("images/photo.png", png())
            .await
            .unwrap();
        let render = |url| {
            app.get(PAGE)
                .header("x-member", "1")
                .header("x-preview", url)
        };
        let path = "page.schema.0.schema.0.props.helperText";
        for url in [
            "",
            "//example.test",
            "/\\example.test",
            "javascript:attack()",
            "java\tscript:x",
            "data:image/png;base64,A",
            "mailto:me",
            "https:///bad",
        ] {
            render(url)
                .await
                .assert_inertia()
                .equals(path, "Keep<p>&lt;photo&gt;</p>");
        }
        for url in [
            "/private?x=1&y=2",
            "photos/1",
            "https://example.test/photo",
            "http://example.test/photo",
        ] {
            render(url).await.assert_inertia().equals(
                path,
                format!(
                    r#"Keep<p><img src="{}" alt="&lt;photo&gt;" width="40"></p>"#,
                    url.replace('&', "&amp;")
                ),
            );
        }
        render("failure").await.assert_status(500);
    })
    .await;
}

#[laravel::test]
async fn the_default_image_tool_follows_the_policy_and_resolves_upload_permission_only_once() {
    let calls = Arc::new(AtomicUsize::new(0));
    let count = calls.clone();
    let content = RichContent::new().upload(photos());
    let editor = |name: &'static str| {
        RichEditor::new(name)
            .rich_content(&content)
            .save_uploaded_file_attachment_using(|_, _| async { Ok("7".to_owned()) })
    };
    let app = common::form_app(
        Form::new("settings").schema(vec![
            editor("existing").without_save_uploaded_file_attachment_using(),
            editor("disabled").file_attachments(move |_: Context| {
                count.fetch_add(1, Ordering::Relaxed);
                async { Ok(false) }
            }),
            editor("custom")
                .file_attachments(false)
                .toolbar_buttons(["attachFiles"]),
            editor("reset")
                .file_attachments(false)
                .without_file_attachments(),
            editor("removed").rich_content(content.clone().without_upload()),
        ]),
    );
    let response = app.get(PAGE).header("x-inertia", "true").await;
    let fields = &response.assert_ok().json()["props"]["page"]["schema"][0]["schema"];
    assert_eq!(calls.load(Ordering::Relaxed), 1);
    assert_eq!(
        fields[0]["props"]["toolbarButtons"][4],
        json!(["table", "attachFiles"])
    );
    assert_eq!(fields[0]["props"]["fileAttachments"]["enabled"], false);
    assert_eq!(fields[1]["props"]["toolbarButtons"][4], json!(["table"]));
    assert_eq!(fields[1]["props"]["fileAttachments"]["enabled"], false);
    assert_eq!(
        fields[2]["props"]["toolbarButtons"],
        json!([["attachFiles"]])
    );
    assert_eq!(fields[2]["props"]["fileAttachments"]["enabled"], false);
    assert_eq!(
        fields[3]["props"]["toolbarButtons"][4],
        json!(["table", "attachFiles"])
    );
    assert_eq!(fields[3]["props"]["fileAttachments"]["enabled"], true);
    assert_eq!(fields[4]["props"]["toolbarButtons"][4], json!(["table"]));
    assert!(fields[4]["props"].get("fileAttachments").is_none());
}

#[laravel::test]
async fn the_toolbar_controls_new_uploads_unless_a_contextual_setting_overrides_it() {
    let editor = RichEditor::new("body")
        .upload(photos())
        .disable_toolbar_buttons(["attachFiles"])
        .save_uploaded_file_attachment_using(|_, _| async { Ok("7".to_owned()) });
    let app = common::form_app(
        Form::new("settings").schema([editor
            .clone()
            .file_attachments(true)
            .without_file_attachments()]),
    );
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.props.fileAttachments.enabled",
        false,
    );
    let editor = editor
        .file_attachments(|context: Context| async move {
            Ok(context.request().header("x-member") == Some("1"))
        })
        .resizable_images(|context: Context| async move {
            Ok(context.request().header("x-member").is_some())
        })
        .uploading_file_message(|context: Context| async move {
            Ok(context
                .request()
                .header("x-message")
                .unwrap_or_default()
                .to_owned())
        });
    let app = common::form_app(Submitted::default().form().schema([editor]));
    app.get(PAGE)
        .header("x-member", "1")
        .header("x-message", "Uploading photo")
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.fileAttachments.enabled", true)
        .equals(
            "page.schema.0.schema.0.props.fileAttachments.resizableImages",
            true,
        )
        .equals(
            "page.schema.0.schema.0.props.fileAttachments.uploadingFileMessage",
            "Uploading photo",
        );
    app.post(METHODS)
        .header("x-member", "2")
        .header("x-filament-upload", "upload")
        .form([("component", "settings.body")])
        .attach("file", Attachment::from_data(png(), "photo.png"))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn rich_content_entries_mark_rendered_plugin_html_but_not_formatter_strings_as_html() {
    let content = RichContent::new().plugins([CitationPlugin]);
    let stored = r#"<p><cite data-ref="ABC/123" onclick="attack()">A &amp; B</cite></p>"#;
    let app = common::form_app(
        Form::new("settings").schema([
            TextEntry::new("saved").rich_content(&content).state(stored),
            TextEntry::new("formatted")
                .rich_content(content)
                .state(stored)
                .format_state_using(|_, _| async { Ok("<strong>Custom</strong>") }),
        ]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.items.0.text",
            json!({"html":r#"<p><cite data-ref="ABC/123">A &amp; B</cite></p>"#, "plain":"A & B"}),
        )
        .equals(
            "page.schema.0.schema.1.props.items.0.text",
            "<strong>Custom</strong>",
        );
}

#[laravel::test]
async fn plugin_text_round_trips_through_browser_state_json_and_escaped_html() {
    let content = RichContent::new().plugins([CitationPlugin]);
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([
        RichEditor::new("html").rich_content(&content),
        RichEditor::new("json").rich_content(&content).json(true),
    ]));
    let limit = "é".repeat(128);
    for (reference, escaped) in [
        ("ABC/123", "ABC/123"),
        ("O'Reilly", "O&#039;Reilly"),
        ("&quot;", "&amp;quot;"),
        (
            r#"A & B"><img src=x onerror="attack()">"#,
            "A &amp; B&quot;&gt;&lt;img src=x onerror=&quot;attack()&quot;&gt;",
        ),
        (limit.as_str(), limit.as_str()),
    ] {
        let document = json!({"type":"doc", "content":[{"type":"paragraph", "content":[{
            "type":"text", "text":"Source", "marks":[{"type":"citation", "attrs":{
                "data-ref":reference, "title":"A & B", "datetime":"2026-12-04T09:30:00Z"
            }}]
        }]}]});
        let html = format!(
            r#"<p><cite data-ref="{escaped}" title="A &amp; B" datetime="2026-12-04T09:30:00Z">Source</cite></p>"#
        );
        let state = json!({"document":document.to_string()});
        app.post(METHODS)
            .json(common::submit(json!({"html":state, "json":state})))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get().unwrap(),
            json!({"html":html, "json":document})
        );
        assert_eq!(content.renderer(document.clone()).to_html(), html);
        assert_eq!(content.renderer(html).to_array(), document);
    }
}

#[test]
fn plugin_document_attributes_and_display_html_have_separate_limits() {
    let content = RichContent::new().plugins([CitationPlugin]);
    for title in [
        "",
        "invalid\ntext",
        "invalid\u{85}text",
        &format!("{}x", "é".repeat(128)),
    ] {
        let renderer = content.renderer(json!({"type":"doc", "content":[{"type":"note", "attrs":{
            "data-kind":"tip", "source":"book/1:2", "title":title, "data-color":"red; position:fixed",
            "onclick":"attack()", "style":"position:fixed", "href":"javascript:attack()",
            "class":"hidden", "constructor":"bad", "data-undeclared":"bad"
        }}]}));
        assert_eq!(
            renderer.to_array()["content"][0]["attrs"],
            json!({"data-kind":"tip", "source":"book/1:2"})
        );
        assert_eq!(renderer.to_html(), r#"<aside data-kind="tip"></aside>"#);
    }
    assert_eq!(
        content.renderer("<article></article>").to_html(),
        format!(r#"<article data-ref="{}"></article>"#, "🙂".repeat(512))
    );
}

#[test]
fn plugin_nodes_marks_and_postprocessing_preserve_only_declared_safe_attributes() {
    let content = RichContent::new().plugins([CitationPlugin]);
    let inline = r#"<aside data-kind="tip"><strong>New</strong> <em>York</em></aside>"#;
    let renderer = content.renderer(inline);
    assert_eq!(renderer.to_text(), "New York");
    assert_eq!(content.renderer(renderer.to_array()).to_html(), inline);
    let renderer = content.renderer(
        r#"<aside data-kind="tip"><p><strong data-weight="heavy" onclick="bad">New</strong></p><p>York</p></aside>"#,
    );
    assert_eq!(renderer.to_text(), "New\nYork");
    assert_eq!(
        content.renderer(renderer.to_array()).to_html(),
        r#"<aside data-kind="tip"><p><strong data-weight="heavy">New</strong></p><p>York</p></aside>"#
    );
    let renderer = content.renderer(
        "<p><a href='javascript:bad' data-extra='bad'>A</a><span class='color' data-color='url(bad)' data-extra='bad'>B</span></p>",
    );
    assert_eq!(renderer.to_html(), "<p>AB</p>");
    let renderer = content.renderer(
        r##"<aside data-kind="tip" onclick="attack()" style="position:fixed"><p><kbd>Esc</kbd><mark data-color="#abc">Next</mark></p></aside>"##,
    );
    let expected = r##"<aside data-kind="tip"><p><kbd>Esc</kbd><mark data-color="#abc" style="background-color: #abc;">Next</mark></p></aside>"##;
    let mut document = renderer.to_array();
    assert_eq!(document["content"][0]["attrs"], json!({"data-kind":"tip"}));
    assert_eq!(renderer.to_html(), expected);
    assert_eq!(content.renderer(expected).to_array(), document);
    document["content"][0]["attrs"]["title"] = json!(["script", "bad"]);
    document["content"][0]["attrs"]["unknown"] = "unsafe".into();
    document["content"][0]["attrs"]["onclick"] = "attack()".into();
    document["content"]
        .as_array_mut()
        .unwrap()
        .push(json!({"type":"raw"}));
    let renderer = RichContentRenderer::new(document)
        .plugins([CitationPlugin])
        .process_nodes_using(|node| {
            if node["type"] == "note" {
                node["attrs"]["data-kind"] = "info".into();
                node["attrs"]["onclick"] = "attack()".into();
            }
        });
    assert_eq!(renderer.to_html(), expected.replace("tip", "info") + "Keep");
    assert_eq!(
        renderer.to_array()["content"][0]["attrs"],
        json!({"data-kind":"tip"})
    );
}

#[laravel::test]
async fn required_accepts_nested_non_text_nodes_but_length_still_measures_text() {
    let content = RichContent::new().plugins([CitationPlugin]);
    let submitted = Submitted::default();
    let editor = RichEditor::new("body")
        .rich_content(&content)
        .required(true);
    let app = common::form_app(submitted.form().schema([editor.clone()]));
    for block in [
        "<hr>",
        "<details></details>",
        "<table><tr><td></td></tr></table>",
        "<div class='grid-layout'><div class='grid-layout-col'></div></div>",
        "<aside data-kind='tip'></aside>",
    ] {
        let renderer = content.renderer(format!("<blockquote>{block}</blockquote>"));
        let body = json!({"document": renderer.to_array().to_string()});
        app.post(METHODS)
            .json(common::submit(json!({"body":body})))
            .await
            .assert_submitted();
        assert_eq!(submitted.get().unwrap()["body"], renderer.to_html());
    }
    let app = common::form_app(submitted.form().schema([editor.min_length(1)]));
    app.post(METHODS)
        .json(common::submit(json!({"body":raw("<hr>")})))
        .await
        .assert_invalid(&["body"]);
}

#[test]
fn expanded_tables_and_grids_fall_back_to_their_text() {
    for html in [
        "<table><tr><td colspan='100' rowspan='2'>A<tr><td>B</table>".to_owned(),
        format!(
            "<table><tr><td colspan=100>A{}</table>",
            "<tr><td>B".repeat(100)
        ),
        format!(
            "<div class='grid-layout'>{}</div>",
            "<div class='grid-layout-col'>A</div>".repeat(13)
        ),
    ] {
        let renderer = RichContentRenderer::new(html);
        assert_eq!(renderer.to_array()["content"][0]["type"], "paragraph");
        assert!(renderer.to_text().starts_with('A'));
        assert_eq!(
            RichContentRenderer::new(renderer.to_array()).to_html(),
            renderer.to_html()
        );
    }
    let renderer = RichContentRenderer::new(
        "<table><tr><th colspan=2 colwidth='0,10000'>A<td colwidth=10001>B</table>",
    );
    let document = renderer.to_array();
    let cells = &document["content"][0]["content"][0]["content"];
    assert_eq!(cells[0]["attrs"], json!({"colspan":2,"colwidth":[0,10000]}));
    assert!(cells[1].get("attrs").is_none());
}

fn apply(name: &str, form: &str, values: &Value) -> Value {
    json!({
        "component": "settings.body", "method": "applySurface", "state": {"format":"essay", "body":null},
        "arguments": {
            "surface": name, "key": name,
            "request": {"component": form, "method": "submit", "arguments": {}, "state": values}
        }
    })
}

#[laravel::test]
async fn image_width_mounts_validates_and_resets_only_when_the_parent_allows_resizing() {
    let editor = RichEditor::new("body")
        .upload(photos())
        .resizable_images(|context: Context| async move { Ok(context.get("format") == "essay") });
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema((TextInput::new("format"), editor)),
    );
    let response = app
        .post(METHODS)
        .json(json!({
            "component":"settings.body", "method":"prepareSurface",
            "state":{"format":"essay", "body":null},
            "arguments":{"surface":"attachFiles", "mount":{"alt":"Oak", "width":315}}
        }))
        .await;
    let form = &response.assert_ok().json()["result"]["schema"][0];
    assert_eq!(form["props"]["state"], json!({"alt":"Oak", "width":315}));
    assert_eq!(form["schema"][1]["props"]["label"], "Width (pixels)");
    let edit = |width: Value| {
        apply(
            "attachFiles",
            "attachFiles",
            &json!({"alt":"Oak", "width":width}),
        )
    };
    for width in [json!(1), json!(10000), Value::Null] {
        app.post(METHODS)
            .json(edit(width.clone()))
            .await
            .assert_ok()
            .assert_json_path("result.result", json!({"alt":"Oak", "width":width}));
    }
    for width in [json!(0), json!(10001), json!(1.5), json!("1")] {
        let response = app.post(METHODS).json(edit(width)).await;
        assert!(response.assert_ok().json()["result"]["errors"]["width"].is_string());
    }
    let mut disabled = edit(json!(999));
    disabled["state"]["format"] = "note".into();
    app.post(METHODS)
        .json(disabled)
        .await
        .assert_ok()
        .assert_json_path("result.result", json!({"alt":"Oak"}));
}

#[laravel::test]
async fn plugin_actions_are_rechecked_and_toolbar_changes_apply_in_declaration_order() {
    let headings = ToolbarButtonGroup::new("Heading")
        .buttons(|context: Context| async move {
            assert_eq!(context.get("format"), "essay");
            Ok(vec!["h1".to_owned(), "h2".to_owned()])
        })
        .textual_buttons(true);
    let editor = RichEditor::new("body")
        .plugins(|context: Context| async move {
            Ok(if context.get("format") == "essay" {
                vec![CitationPlugin]
            } else {
                vec![]
            })
        })
        .tools([RichEditorTool::new("insertCitation").label("Replaced")])
        .tools(|_| async {
            Ok(vec![
                RichEditorTool::new("quote")
                    .icon("quote")
                    .icon_alias("quote-alias")
                    .toggle(true)
                    .hidden_label(false)
                    .active_styling(false)
                    .disabled_when_not_active(true)
                    .active_options(|context: Context| async move {
                        Ok(BTreeMap::from([(
                            "format".to_owned(),
                            context.get("format"),
                        )]))
                    })
                    .extra_attributes([("class", "quote")])
                    .merge_extra_attributes([("class", "custom")]),
            ])
        })
        .disable_all_toolbar_buttons(true)
        .toolbar_buttons(vec![
            "bold".into(),
            "italic".into(),
            "link".into(),
            [headings.clone()].into(),
            ["underline"].into(),
        ])
        .floating_toolbars([("heading", [headings])])
        .disable_toolbar_buttons(|_| async {
            Ok(vec!["h2".into(), "h3".into(), "underline".into()])
        })
        .enable_toolbar_buttons(vec![
            "bold".into(),
            ["h1", "bold", "strike", "strike"].into(),
        ]);
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema((TextInput::new("format").default("essay"), editor)),
    );
    let response = app.get(PAGE).header("x-inertia", "true").await;
    let props = &response.assert_ok().json()["props"]["page"]["schema"][0]["schema"][1]["props"];
    assert_eq!(
        props["toolbarButtons"],
        json!([
            ["italic", "link"],
            [{"label":"Heading", "buttons":["h1"], "textualButtons":true}],
            ["insertCitation"], ["bold"], ["strike"]
        ])
    );
    assert_eq!(
        props["floatingToolbars"][0]["buttons"][0]["buttons"],
        json!(["h1", "h2"])
    );
    assert_eq!(props["extensions"], json!(["citation"]));
    assert_eq!(
        props["tools"],
        json!([
            {"name":"insertCitation","label":"Insert citation","action":"citation"},
            {
                "name":"quote", "label":"Quote", "icon":"quote", "iconAlias":"quote-alias",
                "toggle":true, "hiddenLabel":false, "disabledWhenNotActive":true, "activeStyling":false,
                "activeOptions":{"format":"essay"}, "extraAttributes":{"class":"quote custom"}
            }
        ])
    );
    let mut request = apply(
        "citation",
        "source",
        &json!({"author":"Ada","extra":"Ignored"}),
    );
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_json_path("result.result", json!({"author":"Ada"}));
    request["state"]["format"] = "note".into();
    app.post(METHODS).json(request).await.assert_status(404);
}

#[laravel::test]
async fn explicit_surfaces_override_both_fixed_and_contextual_plugin_actions() {
    for editor in [
        RichEditor::new("body").plugins([CitationPlugin]),
        RichEditor::new("body").plugins(|_| async { Ok(vec![CitationPlugin]) }),
    ] {
        let replacement = Modal::new()
            .heading("Choose a source")
            .schema([Form::new("source").schema([TextInput::new("title").required(true)])])
            .apply_using("source", |_, data: Value| async move { Ok(data) });
        let app = common::form_app(
            Submitted::default()
                .form()
                .schema([editor.surface("citation", replacement)]),
        );
        app.get(PAGE).await.assert_inertia().equals(
            "page.schema.0.schema.0.surfaces.citation.props.heading",
            "Choose a source",
        );
        app.post(METHODS)
            .json(apply(
                "citation",
                "source",
                &json!({"title":"Notes", "author":"Ada"}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.result", json!({"title":"Notes"}));
    }
}

#[laravel::test]
async fn toolbar_queries_skip_removed_dropdowns_and_floating_toolbars_keep_their_order() {
    let removed = ToolbarButtonGroup::new("Removed")
        .buttons(["h2"])
        .icon(|_| async { Err(laravel::Error::msg("removed dropdown icon ran")) });
    let editor = RichEditor::new("body")
        .toolbar_buttons([removed, ToolbarButtonGroup::new("Style").buttons(["h1"])])
        .disable_toolbar_buttons(["h2"])
        .floating_toolbars([("table", ["link"]), ("paragraph", ["bold"])]);
    assert!(editor.has_custom_toolbar_buttons());
    assert!(
        !editor
            .clone()
            .without_toolbar_buttons()
            .has_custom_toolbar_buttons()
    );
    let app = common::form_app(Form::new("settings").schema([
        editor.clone().helper_text(move |context: Context| {
            let editor = editor.clone();
            async move {
                assert!(editor.has_toolbar_button(["h2", "h1"], &context).await?);
                assert!(!editor.has_toolbar_button("h2", &context).await?);
                Ok("Choose a style".to_owned())
            }
        }),
        RichEditor::new("summary").floating_toolbars(|_| async {
            Ok(vec![
                ("table".to_owned(), vec!["link".into()]),
                ("paragraph".to_owned(), vec!["bold".into()]),
            ])
        }),
        RichEditor::new("footer"),
    ]));
    let response = app.get(PAGE).header("x-inertia", "true").await;
    let fields = &response.assert_ok().json()["props"]["page"]["schema"][0]["schema"];
    for index in [0, 1] {
        assert_eq!(
            fields[index]["props"]["floatingToolbars"],
            json!([
                {"node":"table", "buttons":["link"]},
                {"node":"paragraph", "buttons":["bold"]}
            ])
        );
    }
    assert_eq!(fields[2]["props"]["floatingToolbars"][0]["node"], "grid");
    assert_eq!(fields[2]["props"]["floatingToolbars"][1]["node"], "table");
}

#[laravel::test]
async fn color_mounts_and_grid_presets_are_validated_in_their_own_forms() {
    let content = RichContent::new().text_colors([("brand", TextColor::new("Brand", "#123456"))]);
    let editor = RichEditor::new("body")
        .rich_content(content)
        .custom_text_colors(|context: Context| async move { Ok(context.get("format") == "essay") });
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema((TextInput::new("format"), editor)),
    );
    for (color, key) in [("brand", "color"), ("#abc", "customColor")] {
        let response = app
            .post(METHODS)
            .json(json!({
                "component":"settings.body", "method":"prepareSurface",
                "state":{"format":"essay", "body":null},
                "arguments":{"surface":"textColor", "mount":{"color":color}}
            }))
            .await;
        let draft = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        assert_eq!(draft[key], color);
        app.post(METHODS)
            .json(apply("textColor", "textColor", draft))
            .await
            .assert_ok()
            .assert_json_path("result.result.color", color);
    }
    let mut denied = apply("textColor", "textColor", &json!({"customColor":"#abc"}));
    denied["state"]["format"] = "note".into();
    app.post(METHODS)
        .json(denied)
        .await
        .assert_ok()
        .assert_json_path("result.result.color", Value::Null);
    let response = app
        .post(METHODS)
        .json(json!({
            "component":"settings.body", "method":"prepareSurface",
            "state":{"body":null}, "arguments":{"surface":"grid"}
        }))
        .await;
    let old = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
    assert_eq!(old["columns"], 2);
    let mut preset = apply("grid", "grid", old);
    preset["method"] = "surface".into();
    let draft = &mut preset["arguments"]["request"];
    draft["state"]["preset"] = "two_end_fourth".into();
    draft["method"] = "afterStateUpdated".into();
    draft["old"] = old.clone();
    draft["updated"] = json!(["preset"]);
    let response = app.post(METHODS).json(preset).await;
    let mut draft = response.assert_ok().json()["result"]["state"].clone();
    assert_eq!(draft["startSpan"], 3);
    draft["endSpan"] = 2.into();
    app.post(METHODS)
        .json(apply("grid", "grid", &draft))
        .await
        .assert_ok()
        .assert_json_path("result.result.columns", json!([3, 2]));
    draft["startSpan"] = 13.into();
    let response = app.post(METHODS).json(apply("grid", "grid", &draft)).await;
    assert!(response.assert_ok().json()["result"]["errors"]["startSpan"].is_string());
}

#[test]
fn stored_html_uses_browser_recovery_and_safe_links() {
    let examples: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/rich-editor.json"))
            .expect("rich editor examples");
    for example in examples {
        let renderer = RichContentRenderer::new(example["html"].clone());
        assert_eq!(renderer.to_html(), example["expected"]);
        assert_eq!(
            RichContentRenderer::new(renderer.to_array()).to_html(),
            example["expected"]
        );
        assert_eq!(
            RichContentRenderer::new(example["expected"].clone()).to_html(),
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

#[laravel::test]
async fn a_table_image_at_the_document_depth_limit_survives_html_storage_and_plugin_sanitization() {
    let mut node = json!({"type":"image", "attrs":{"id":"7", "alt":"Tree"}});
    for kind in ["paragraph", "tableCell", "tableRow", "table"]
        .into_iter()
        .chain(repeat_n("blockquote", 95))
    {
        let mut parent = json!({"type":kind});
        parent["content"] = Value::Array(vec![node]);
        node = parent;
    }
    let mut document = json!({"type":"doc"});
    document["content"] = Value::Array(vec![node]);
    let body = json!({"document":document.to_string()});
    let expected = format!(
        r#"{}<table><tbody><tr><td><p><img data-id="7" alt="Tree"></p></td></tr></tbody></table>{}"#,
        "<blockquote>".repeat(95),
        "</blockquote>".repeat(95),
    );
    let content = RichContent::new().upload(photos());
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            RichEditor::new("plain").rich_content(&content),
            RichEditor::new("plugin")
                .rich_content(&content)
                .plugins([CitationPlugin]),
        ]),
    );
    app.scope(async || {
        storage::fake("local")
            .unwrap()
            .put("images/photo.png", png())
            .await
            .unwrap();
        app.post(METHODS)
            .header("x-member", "1")
            .json(common::submit(json!({"plain": body, "plugin": body})))
            .await
            .assert_submitted();
        let saved = submitted.get().unwrap();
        assert_eq!(saved["plain"], expected);
        let renderer = content
            .renderer(saved["plain"].clone())
            .plugins([CitationPlugin]);
        let reopened = renderer.to_array();
        assert_eq!(reopened, document);
        assert_eq!(
            renderer.to_html(),
            expected.replace(r#"<img data-id="7" alt="Tree">"#, "Tree")
        );
        assert_eq!(saved["plugin"], expected);
        app.post(METHODS)
            .header("x-member", "2")
            .json(common::submit(
                json!({"plain": {"document": reopened.to_string()}}),
            ))
            .await
            .assert_errors(&["plain"]);

        let too_deep = format!("<blockquote>{expected}</blockquote>");
        assert_eq!(content.renderer(too_deep).to_text(), "");
    })
    .await;
}

#[test]
fn html_wrappers_are_bounded_separately_from_the_document_depth() {
    let wrapped = |levels| {
        format!(
            "{}<img data-id=\"7\" alt=\"Tree\">{}",
            "<span>".repeat(levels),
            "</span>".repeat(levels),
        )
    };
    assert_eq!(
        RichContentRenderer::new(wrapped(149)).to_html(),
        "<p>Tree</p>"
    );
    assert_eq!(RichContentRenderer::new(wrapped(150)).to_html(), "");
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
        "<p>beforeafter</p><table><tbody><tr><td><p>cell</p></td></tr></tbody></table>"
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
        .rich_content(&content)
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
        submitted.form().schema(vec![
            RichEditor::new("html").json(false).rich_content(&content),
            RichEditor::new("html").key("alternate").hidden(true),
            RichEditor::new("document")
                .rich_content(&content)
                .json(false)
                .without_json()
                .link_protocols(["http"])
                .without_link_protocols(),
            RichEditor::new("plain")
                .rich_content(&content)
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
