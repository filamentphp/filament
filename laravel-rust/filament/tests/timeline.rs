//! Timeline source configuration and method dispatch.

use crate::common;

use std::collections::BTreeMap;

use filament::expression::state;
use filament::forms::{BoxFuture, Form, TextInput};
use filament::schemas::{Method, Section, Timeline, TimelinePage, TimelineSource};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;

#[derive(Debug)]
struct Updates(&'static str);

impl TimelineSource for Updates {
    fn key(&self) -> &str {
        self.0
    }

    fn kind(&self) -> &'static str {
        "text"
    }

    fn page<'a>(
        &'a self,
        _: &'a Context,
        _: Option<&'a str>,
        _: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async { Ok(Some(TimelinePage::default())) })
    }
}

#[derive(Debug)]
struct Notices;

impl TimelineSource for Notices {
    fn key(&self) -> &'static str {
        "notices"
    }

    fn kind(&self) -> &'static str {
        "text"
    }

    fn page<'a>(
        &'a self,
        _: &'a Context,
        _: Option<&'a str>,
        _: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async { Ok(None) })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::from([
            (
                "available".to_owned(),
                Method::new(|_, _: IgnoredAny| async { Ok(false) }),
            ),
            (
                "publish".to_owned(),
                Method::write(|_, _: IgnoredAny| async { Ok(()) }),
            ),
        ])
    }
}

fn app(timeline: Timeline) -> Application {
    common::app([Panel::new("admin").pages([Page::new("settings").content([timeline])])])
}

#[laravel::test]
async fn a_timeline_renders_its_own_and_inherited_disabled_expressions() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("status").default("closed"),
            Section::new("Updates")
                .disabled(state("status").is("closed"))
                .schema([Timeline::new().disabled(state("status").is("draft"))]),
        )),
    );

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1.schema.0.props.disabled",
            json!(true),
        )
        .equals(
            "page.schema.0.schema.1.schema.0.expressions.disabled",
            json!({"any": [
                {"eq": [{"state": "status"}, {"value": "closed"}]},
                {"eq": [{"state": "status"}, {"value": "draft"}]}
            ]}),
        );
}

#[laravel::test]
async fn mixed_sources_keep_method_modes_and_replace_previous_registrations() {
    let sources: Vec<Box<dyn TimelineSource>> = vec![Updates("updates").into(), Notices.into()];
    let app = app(Timeline::new()
        .key("feed")
        .disabled(true)
        .sources([Updates("old")])
        .sources(sources));

    app.post(common::METHODS)
        .json(json!({ "component": "feed", "method": "getTimeline" }))
        .await
        .assert_ok()
        .assert_json_path(
            "result",
            json!({"sources": [{
                "key": "updates", "type": "text", "props": {}, "entries": [], "nextCursor": null
            }]}),
        );
    app.post(common::METHODS)
        .json(json!({ "component": "feed", "method": "notices:available" }))
        .await
        .assert_ok()
        .assert_json_path("result", false);
    app.post(common::METHODS)
        .json(json!({ "component": "feed", "method": "notices:publish" }))
        .await
        .assert_status(403);
    app.post(common::METHODS)
        .json(json!({ "component": "feed", "method": "available" }))
        .await
        .assert_status(404);
}

#[laravel::test]
async fn invalid_source_keys_stop_the_panel_at_startup() {
    for key in ["", "  ", "news:read", "news"] {
        let error = app(Timeline::new().sources([Updates("news"), Updates(key)]))
            .boot()
            .await
            .expect_err("invalid source key");
        assert!(
            error
                .to_string()
                .contains("timeline sources need unique, nonempty keys without colons")
        );
    }
}

#[laravel::test]
async fn focus_requires_a_source_and_an_entry_id_as_strings() {
    let app = app(Timeline::new().sources([Updates("updates")]));
    for focus in [
        json!({"source": "updates"}),
        json!({"source": "updates", "id": 1}),
        json!(["updates", "1"]),
    ] {
        app.post(common::METHODS)
            .json(json!({ "component": "timeline", "method": "getTimeline", "arguments": {"focus": focus} }))
            .await
            .assert_status(422);
    }
}
