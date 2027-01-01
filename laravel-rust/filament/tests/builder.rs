//! Builder blocks and custom typed collections.

use crate::common;

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::builder::Block;
use filament::forms::{
    BoxFuture, Builder, Field, FieldBase, Form, Repeater, ResolvedField, TextInput,
};
use filament::props::{Prop, Props};
use filament::schemas::{Breakpoint, Method, Responsive};
use filament::{Context, HtmlString, Page, Panel, Schema};
use laravel::auth::Access;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the catalogue, labels and lazy fields share one builder"
)]
async fn the_catalogue_resolves_beside_the_builder_and_labels_and_lazy_fields_inside_the_block() {
    let body = Builder::new("body")
        .block_icons(true)
        .block_picker_columns([(Breakpoint::Md, 2)])
        .block_picker_columns(|_: Context| async { Ok(Responsive::from(3)) })
        .block_previews(|context: Context| async move { Ok(context.get("prefix") == "Preview") })
        .search_prompt(HtmlString::new("<b>Find</b> a block"))
        .blocks(|context: Context| async move {
            Ok(vec![
                Block::group(
                    "Content",
                    [Block::new("heading")
                        .icon("heroicon-o-h1")
                        .columns(2)
                        .gap(false)
                        .max_items(|_: Context| async { Ok(Some(2)) })
                        .label(|context: Context| async move {
                            Ok(match (context.item_key(), context.item_index()) {
                                (Some(key), Some(index)) => format!(
                                    "{key}:{index} {}",
                                    context.get_string("title").unwrap_or_default()
                                ),
                                _ => String::new(),
                            })
                        })
                        .schema(|_: Context| async {
                            Ok(Schema::new((
                                Builder::new("links").blocks([Block::new("link")]),
                                TextInput::new("title").live(true),
                                TextInput::new("subtitle").default(|context: Context| async move {
                                    Ok(format!(
                                        "{}{}",
                                        context.get_string("../../../prefix").unwrap_or_default(),
                                        context.get_string("title").unwrap_or_default()
                                    ))
                                }),
                            ))
                            .lazy_loaded(
                                |context: Context| async move { Ok(context.get("title") == "us") },
                            ))
                        })],
                ),
                Block::new("line_break"),
                Block::new("image").hidden(context.get("prefix") == "About "),
                Block::new("secret").authorize(false),
            ])
        });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({"body":{"first":{"type":"heading","data":{"title":"us"}}}}))
            })
            .schema((TextInput::new("prefix").default("About "), body)),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &page["props"]["page"]["schema"][0];
    let builder = &form["schema"][1];
    let props = &builder["props"];
    assert_eq!(
        props["blockPickerColumns"],
        json!({"default":1,"md":2,"lg":3})
    );
    assert_eq!(props["blockPickerWidth"], "2xl");
    assert_eq!(props["searchPrompt"], "Find a block");
    assert_eq!(
        props["blocks"],
        json!([
            {"name":"line_break","label":"Line break","group":null,"icon":null},
            {"name":"heading","label":"Heading","group":"Content","icon":"heroicon-o-h1"},
        ])
    );
    let item = &builder["schema"][1];
    assert_eq!(item["props"]["label"], "first:0 us");
    assert_eq!(
        item["schemaLayout"],
        json!({"columns": {"lg": 2}, "gap": "none"})
    );
    assert_eq!(
        item["lazyLoaded"]["fields"],
        json!([
            "body.first.data.links",
            "body.first.data.title",
            "body.first.data.subtitle"
        ])
    );
    assert_eq!(
        item["lazyLoaded"]["typedCollections"],
        json!(["body.first.data.links"])
    );
    let state = &form["props"]["state"];
    assert_eq!(state["body.first.data.subtitle"], "About us");
    let loaded = app
        .post(METHODS)
        .json(json!({
            "form": "settings", "component": "settings.body.first",
            "method": "filament:load", "state": state
        }))
        .await
        .assert_ok()
        .json();
    let fields = loaded["result"]["schema"].as_array().unwrap();
    let title = &fields[fields.len() - 2];
    assert_eq!(title["key"], "settings.body.first.title");
    assert_eq!(title["props"]["name"], "body.first.data.title");
}

#[laravel::test]
async fn block_layout_uses_the_filled_data_scope_and_inherits_schema_defaults() {
    let heading = Block::new("heading")
        .columns([(Breakpoint::Md, 2)])
        .columns(|context: Context| async move {
            assert_eq!(context.item_key(), Some("first"));
            assert_eq!(context.item_index(), Some(0));
            assert_eq!(context.get("../../../prefix"), "About");
            Ok(if context.get("title") == "us" { 3 } else { 1 })
        })
        .columns(when(state("title").is("us"), 4, 2))
        .gap(|_| async { Ok(None) })
        .dense(|_| async { Err::<bool, _>(laravel::Error::msg("no gap to halve")) })
        .schema(|_| async {
            Ok(Schema::new([TextInput::new("title").default("us")])
                .columns(|_| async { Ok(0) })
                .gap(|context: Context| async move { Ok(context.get("title") != "us") })
                .root_heading_level(3))
        });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"body":{"first":{"type":"heading","data":{}}}})) })
            .schema((
                TextInput::new("prefix").default("About"),
                Builder::new("body").blocks([heading]),
            )),
    );
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.schema.1.schemaLayout",
        json!({
            "columns": [
                {"md":2,"lg":3},
                {"if":[{"eq":[{"state":"body.first.data.title"},{"value":"us"}]},{"value":{"lg":4}},{"value":{"lg":2}}]}
            ],
            "gap":"none",
            "rootHeadingLevel":3
        }),
    );
}

#[laravel::test]
async fn access_decisions_survive_add_and_submit_and_a_hidden_block_is_not_a_denied_block() {
    let submitted = Submitted::default();
    let body = Builder::new("body").blocks([
        Block::new("secret")
            .authorize(|_: Context| async { Ok(Access::deny_as_not_found()) })
            .schema(|_: Context| async {
                Err::<Schema, _>(laravel::Error::msg("denied schema ran"))
            }),
        Block::new("hidden").visible(false),
        Block::new("heading").schema([TextInput::new("title").default("New")]),
    ]);
    let app = common::form_app(submitted.form().schema([body]));
    let add = |name: &str| {
        common::call(
            "settings.body.@addButton.button",
            "action",
            json!({"block":name, "title":"forged"}),
            json!({"body":[]}),
        )
    };
    app.post(METHODS)
        .json(add("secret"))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(add("hidden"))
        .await
        .assert_forbidden();
    app.post(METHODS)
        .json(add("unknown"))
        .await
        .assert_status(422);
    let added = app
        .post(METHODS)
        .json(add("heading"))
        .await
        .assert_ok()
        .json();
    let key = added["state"]["body"][0].as_str().unwrap();
    assert_eq!(added["state"][format!("body.{key}.data.title")], "New");
    app.post(METHODS)
        .json(common::submit(json!({"body":["a"],"body.a.type":"secret"})))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(common::submit(json!({"body":["a"],"body.a.type":"hidden"})))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"body":[{"type":"hidden","data":{}}]}))
    );
}

#[laravel::test]
async fn adding_a_preview_starts_with_an_empty_schema_scope_even_between_existing_items() {
    let heading = Block::new("heading")
        .columns(
            |context: Context| async move { Ok(if context.get("title") == "New" { 2 } else { 1 }) },
        )
        .dense(|context: Context| async move { Ok(context.get("locale") == "en") })
        .schema(|context: Context| async move {
            let title = match (context.item_key(), context.item_index()) {
                (None, None) if context.get("title").is_null() => {
                    context.get_string("../../../prefix")
                }
                _ => context.get_string("title"),
            };
            Ok(vec![
                TextInput::new("title").default(title.unwrap_or_default()),
                TextInput::new("locale").default(|context: Context| async move {
                    Ok(context
                        .ancestor_drafts()
                        .last()
                        .and_then(|owner| owner["language"].as_str())
                        .unwrap_or_default()
                        .to_owned())
                }),
            ])
        });
    let app = common::form_app(Form::new("settings").schema((
        TextInput::new("prefix"),
        TextInput::new("language"),
        Builder::new("body").block_previews(true).blocks([heading]),
    )));
    let state = json!({
        "prefix": "New", "language": "en", "body": ["a", "b"],
        "body.a.type": "heading", "body.a.data.title": "One",
        "body.b.type": "heading", "body.b.data.title": "Two"
    });
    for (button, mount) in [
        (
            "settings.body.@addButton.button",
            json!({"block": "heading"}),
        ),
        (
            "settings.body.a.@addBetweenButton.button",
            json!({"identity": "heading", "block": "heading"}),
        ),
    ] {
        let opened = app
            .post(METHODS)
            .json(common::call(
                button,
                "prepareSurface",
                json!({"surface": "modal", "mount": mount}),
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            opened["result"]["schema"][0]["props"]["state"],
            json!({"title": "New", "locale": "en"})
        );
        assert_eq!(
            opened["result"]["schema"][0]["schemaLayout"],
            json!({"columns": {"lg": 2}, "gap": "compact"})
        );
    }
}

#[laravel::test]
async fn editing_a_preview_validates_the_draft_without_converting_values_or_losing_nested_keys() {
    let submitted = Submitted::default();
    let body = Builder::new("body")
        .block_previews(true)
        .block_previews_are_interactive(true)
        .blocks([
            Block::new("heading").preview("heading").schema((
                TextInput::new("title")
                    .required(true)
                    .fill_using(|_, value| async move {
                        Ok(json!(format!(
                            "Loaded {}",
                            value.as_str().unwrap_or_default()
                        )))
                    })
                    .submit_using(|_, value| async move {
                        Ok(json!(format!(
                            "Saved {}",
                            value.as_str().unwrap_or_default()
                        )))
                    }),
                Repeater::new("links").schema([TextInput::new("url")]),
            )),
            Block::new("image"),
        ]);
    let app = common::form_app(submitted.form().schema([body]));
    let state = json!({
        "body": ["a", "b"],
        "body.a.type": "heading", "body.a.data.title": "One", "body.a.data.links": [],
        "body.b.type": "heading", "body.b.data.title": "Two",
        "body.b.data.links": ["k"], "body.b.data.links.k.url": "before"
    });
    let component = "settings.body.b.@editButton.button";
    let prepared = app
        .post(METHODS)
        .json(common::call(
            component,
            "prepareSurface",
            json!({"surface":"modal","mount":{"identity":"heading"}}),
            state.clone(),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        prepared["result"]["schema"][0]["props"]["state"],
        json!({"title":"Two","links":["k"],"links.k.url":"before"})
    );
    let edit = |title: &str, identity: &str| {
        common::call(
            component,
            "applySurface",
            json!({
                "surface": "modal", "key": "modal", "mount": {"identity": identity},
                "request": {
                    "component": "form", "method": "submit", "arguments": {},
                    "state": {"title": title, "links": ["k"], "links.k.url": "after", "extra": "ignored"}
                }
            }),
            state.clone(),
        )
    };
    app.post(METHODS)
        .json(edit("Three", "image"))
        .await
        .assert_status(422);
    let invalid = app
        .post(METHODS)
        .json(edit("", "heading"))
        .await
        .assert_ok()
        .json();
    assert!(invalid["result"]["errors"]["title"].is_string());
    let edited = app
        .post(METHODS)
        .json(edit("Three", "heading"))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        edited["state"],
        json!({"body.b.data.title":"Three", "body.b.data.links.k.url":"after"})
    );
    app.post(METHODS)
        .json(common::submit(common::holding(
            state,
            edited["state"].clone(),
        )))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap()["body"][1]["data"],
        json!({"title":"Saved Three", "links":[{"url":"after"}]})
    );
}

#[derive(Clone, Debug)]
struct Sections(Repeater);

impl Field for Sections {
    fn base(&self) -> &FieldBase {
        self.0.base()
    }
    fn base_mut(&mut self) -> &mut FieldBase {
        self.0.base_mut()
    }
    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }
    fn item_schema(&self) -> Option<&Prop<Schema>> {
        self.0.item_schema()
    }
    fn item_identity(&self) -> Option<&str> {
        Some("type")
    }
    #[expect(
        clippy::unnecessary_literal_bound,
        reason = "the `Field` trait lets other fields return a path they own"
    )]
    fn item_data_path(&self) -> &str {
        "fields"
    }
}

#[laravel::test]
async fn custom_collections_restore_protected_fields_only_for_the_same_key_and_type() {
    let submitted = Submitted::default();
    let sections = Sections(
        Repeater::new("body").schema([TextInput::new("code")
            .disabled(true)
            .submitted_when_disabled(true)
            .default("new")]),
    );
    let app = common::form_app(submitted.form().schema([sections]).fill_using(|_| async {
        Ok(json!({"body": {
            "first": {"type": "heading", "fields": {"code": "one"}},
            "second": {"type": "heading", "fields": {"code": "two"}},
            "changed": {"type": "paragraph", "fields": {"code": "three"}}
        }}))
    }));
    app.post(METHODS)
        .json(common::submit(json!({
            "body": ["second", "first", "copy", "changed"],
            "body.second.type": "heading", "body.first.type": "heading",
            "body.copy.type": "heading", "body.changed.type": "heading",
            "body.second.fields.code": "forged"
        })))
        .await
        .assert_submitted();
    let values = submitted.get().unwrap();
    let codes = values["body"]
        .as_array()
        .unwrap()
        .iter()
        .map(|item| item["fields"]["code"].as_str().unwrap())
        .collect::<Vec<_>>();
    assert_eq!(codes, ["two", "one", "new", "new"]);
}

#[laravel::test]
async fn replacing_a_block_at_the_same_key_does_not_restore_undeclared_browser_fields() {
    let trigger = TextInput::new("trigger").after_state_updated(|context: Context| async move {
        context.set("body.a", json!({"type": "heading", "data": {}}));
        Ok(())
    });
    let body = Builder::new("body").blocks([
        Block::new("divider"),
        Block::new("heading").schema([TextInput::new("title").default("New")]),
    ]);
    let app = common::form_app(Form::new("settings").schema((trigger, body)));
    let state = json!({
        "trigger": "change", "body": ["a"], "body.a.type": "divider",
        "body.a.data.title": "forged"
    });
    let updated = app
        .post(METHODS)
        .json(common::update("trigger", &state))
        .await
        .assert_ok()
        .json();
    assert_eq!(updated["state"]["body.a.type"], "heading");
    assert_eq!(updated["state"]["body.a.data.title"], "New");
}

#[laravel::test]
async fn cloning_refreshes_nested_keys_and_clears_record_selectors_but_preserves_types() {
    let children = Builder::new("children").blocks([Block::new("content").schema((
        Repeater::new("links")
            .record_identity(true)
            .schema([TextInput::new("url")]),
        Repeater::new("notes").schema([TextInput::new("text")]),
    ))]);
    for typed in [true, false] {
        let form = Form::new("settings");
        let form = if typed {
            form.schema([Builder::new("body")
                .cloneable(true)
                .blocks([Block::new("group").schema([children.clone()])])])
        } else {
            form.schema([Repeater::new("body")
                .cloneable(true)
                .schema([children.clone()])])
        };
        let app = common::form_app(form);
        let path = if typed { "data.children" } else { "children" };
        let child = format!("body.source.{path}.child");
        let mut state = json!({
            "body": ["source"], (format!("body.source.{path}")): ["child"],
            (format!("{child}.type")): "content",
            (format!("{child}.data.links")): ["link"],
            (format!("{child}.data.links.link._record")): 17,
            (format!("{child}.data.links.link.url")): "example.com",
            (format!("{child}.data.notes")): ["note"],
            (format!("{child}.data.notes.note.text")): "Hello"
        });
        if typed {
            state["body.source.type"] = json!("group");
        }
        let cloned = app
            .post(METHODS)
            .json(common::call(
                "settings.body",
                "clone",
                json!({"item": "source"}),
                state,
            ))
            .await
            .assert_ok()
            .json();
        let returned = &cloned["state"];
        let copy = returned["body"][1].as_str().unwrap();
        if typed {
            assert_eq!(returned[format!("body.{copy}.type")], "group");
        }
        let key = returned[format!("body.{copy}.{path}")][0].as_str().unwrap();
        assert_ne!(key, "child");
        let child = format!("body.{copy}.{path}.{key}");
        assert_eq!(returned[format!("{child}.type")], "content");
        let link = returned[format!("{child}.data.links")][0].as_str().unwrap();
        let note = returned[format!("{child}.data.notes")][0].as_str().unwrap();
        assert_ne!(link, "link");
        assert_ne!(note, "note");
        assert!(returned[format!("{child}.data.links.{link}._record")].is_null());
        assert_eq!(
            returned[format!("{child}.data.links.{link}.url")],
            "example.com"
        );
        assert_eq!(returned[format!("{child}.data.notes.{note}.text")], "Hello");
    }
}

#[laravel::test]
async fn malformed_typed_envelopes_are_rejected_before_running_a_method() {
    let app = common::form_app(Form::new("settings").schema([Sections(Repeater::new("body"))]));
    for patch in [
        json!({"body":{}}),
        json!({"body":[{"type":"heading"}]}),
        json!({"body":["bad.key"]}),
        json!({"body":["a","a"]}),
        json!({"body.a.type":["heading"]}),
        json!({"body.a.fields":{"title":"raw"}}),
        json!({"body.a":{"type":"heading"}}),
    ] {
        let state = common::holding(json!({"body":["a"],"body.a.type":"heading"}), patch);
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_status(422);
    }
}

#[laravel::test]
async fn item_actions_read_the_root_and_validate_the_selected_data_before_submit() {
    let action =
        Action::new("inspect").action(Method::write(|context: Context, _: Value| async move {
            Ok(json!([
                context.get("type"),
                context.parent_repeater_item_state().await?
            ]))
        }));
    let body = Builder::new("body")
        .extra_item_actions([
            action,
            Action::new("read").action(Method::write(|_, _: Value| async { Ok("old") })),
        ])
        .extra_item_actions(|context: Context| async move {
            let title = context.get("data.title");
            Ok(vec![Action::new("read").action(Method::write(
                move |_, _: Value| {
                    let title = title.clone();
                    async move { Ok(title) }
                },
            ))])
        })
        .blocks(
            [Block::new("heading").schema([TextInput::new("title").required(true).distinct()])],
        );
    let app = common::form_app(Submitted::default().form().schema([body]));
    let mut state = json!({
        "body": ["a", "b"], "body.a.type": "heading", "body.a.data.title": "One",
        "body.b.type": "heading", "body.b.data.title": ""
    });
    let inspect = common::call(
        "settings.body.a.@extraItemActions.inspect",
        "action",
        json!({}),
        state.clone(),
    );
    let result = app.post(METHODS).json(inspect).await.assert_ok().json();
    assert_eq!(result["result"], json!(["heading", {"title":"One"}]));
    let read = common::call(
        "settings.body.a.@extraItemActions.read",
        "action",
        json!({}),
        state.clone(),
    );
    let result = app.post(METHODS).json(read).await.assert_ok().json();
    assert_eq!(result["result"], "One");
    state["body.b.data.title"] = json!("One");
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_errors(&["body.a.data.title", "body.b.data.title"]);
}

#[laravel::test]
async fn a_fixed_catalogue_is_checked_at_startup_and_builtin_messages_follow_the_request_locale() {
    for blocks in [
        vec![Block::new(" ")],
        vec![Block::group("Text", [Block::new("title")]).authorize(false)],
        vec![
            Block::group("Text", [Block::new("title")])
                .hidden(|_: Context| async { panic!("a group must never resolve block settings") }),
        ],
        vec![
            Block::new("text"),
            Block::group("Other", [Block::new("text")]),
        ],
        vec![Block::new("text").schema([TextInput::new("name"), TextInput::new("name")])],
    ] {
        let app =
            common::form_app(Form::new("settings").schema([Builder::new("body").blocks(blocks)]));
        let error = app.boot().await.expect_err("invalid catalogue");
        assert!(error.to_string().contains("body"), "{error}");
    }
    let key = "filament-forms::components.builder.block_picker.search_prompt";
    let form = Form::new("settings").schema([Builder::new("body").blocks([
        Block::new("heading").label(key).translate_label(true),
        Block::new("line")
            .label(key)
            .translate_label(true)
            .translate_label(false),
    ])]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);
    for (locale, prompt) in [("ar", "البحث في العناصر"), ("en", "Search blocks")] {
        app.get(PAGE)
            .header("X-Locale", locale)
            .await
            .assert_inertia()
            .equals("page.schema.0.schema.0.props.searchPrompt", prompt)
            .equals("page.schema.0.schema.0.props.blocks.0.label", prompt)
            .equals("page.schema.0.schema.0.props.blocks.1.label", key);
    }
}
