use laravel::Application;
use laravel::inertia::{self, RootPage};
use laravel::testing::prelude::*;
use laravel::view::Html;

use crate::actions::{Action, ActionGroup};
use crate::schemas::{Badge, Button, Component, CustomComponent, Section};
use crate::{Page, Panel, Size};

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        Ok(Html::raw(page.body().to_string()))
    }
}

#[laravel::test]
async fn a_slot_gives_its_default_triggers_only_to_the_actions_and_groups_directly_inside_it() {
    let slot = CustomComponent::new("slot", ())
        .key("slot")
        .default_triggers(
            Badge::new().size(Size::Small).into(),
            Button::new().badge("2").into(),
        )
        .schema(vec![
            Component::from(Action::new("first")),
            Action::new("second").link().into(),
            Section::new("Nested").schema([Action::new("deep")]).into(),
            ActionGroup::new("group")
                .actions([Action::new("item")])
                .into(),
        ]);
    let app = Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_DEBUG", "true"),
            ("CACHE_STORE", "memory"),
            ("INERTIA_SSR", "false"),
            ("SESSION_DRIVER", "memory"),
        ])
        .with_providers(move |providers| {
            providers
                .add(Panel::new("admin").pages([Page::new("settings").content([slot.clone()])]));
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .create();

    let response = app.get("/admin/settings").await;
    let page = response.assert_inertia();
    let schema = page.prop("page.schema.0.schema").unwrap();
    assert_eq!(schema[0]["props"]["trigger"], "badge");
    assert_eq!(schema[0]["props"]["size"], "sm");
    assert_eq!(schema[1]["props"]["trigger"], "link");
    assert_eq!(schema[1]["props"]["size"], "sm");
    assert_eq!(schema[2]["schema"][0]["props"]["trigger"], "button");
    assert!(schema[2]["schema"][0]["props"].get("size").is_none());
    assert_eq!(schema[3]["props"]["trigger"], "button");
    assert_eq!(schema[3]["props"]["badge"], "2");
    assert_eq!(schema[3]["schema"][0]["props"]["trigger"], "dropdownItem");
}
