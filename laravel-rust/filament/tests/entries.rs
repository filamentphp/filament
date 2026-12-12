//! Entry value resolution, presentation and subject scopes.

mod common;

use std::panic::catch_unwind;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Alignment, Form, Repeater, TextInput};
use filament::props::{Prop, Props};
use filament::schema::{Component, CustomComponent, Entry, Section, Text, TextEntry};
use filament::{Context, Page, Panel, Schema, Subject};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Value;

use common::{METHODS, PAGE};

struct Company {
    name: &'static str,
    contact: &'static str,
}

struct Contact(&'static str);

#[laravel::test]
async fn entries_read_the_current_and_parent_subjects_of_each_item_without_affecting_siblings() {
    let company = Subject::of::<Company>().resolve_using(|context: Context| async move {
        match context.get_string("_record").as_deref() {
            Some("a") => Ok(Company {
                name: "Acme",
                contact: "Ada",
            }),
            Some("b") => Ok(Company {
                name: "Bright",
                contact: "Bea",
            }),
            _ => Err(laravel::abort(403)),
        }
    });
    let contact = Subject::of::<Contact>().resolve_using(|context: Context| async move {
        let company = context.subject::<Company>()?.expect("company");
        Ok(Contact(company.contact))
    });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({ "companies": [{ "_record": "a" }, { "_record": "b" }] }))
            })
            .schema([Repeater::new("companies").record_identity(true).schema([
                Component::from(TextInput::new("name").default("Editable")),
                Section::new("Company")
                    .subject(company)
                    .schema([
                        TextEntry::new("contact")
                            .subject(contact)
                            .value(|context: Context| async move {
                                let contact = context.subject::<Contact>()?.expect("contact");
                                Ok(json!(contact.0))
                            })
                            .tooltip(|context: Context| async move {
                                let company =
                                    context.parent_subject::<Company>()?.expect("company");
                                Ok(format!(
                                    "{} at {}",
                                    context.entry_value().as_str().expect("name"),
                                    company.name
                                ))
                            }),
                        TextEntry::new("name").value(|context: Context| async move {
                            assert!(context.entry_value().is_null());
                            Ok(json!(context.subject::<Company>()?.expect("company").name))
                        }),
                    ])
                    .into(),
            ])]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.schema.0.props.tooltip",
            "Ada at Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.schema.1.props.value",
            "Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.0.props.tooltip",
            "Bea at Bright",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.1.props.value",
            "Bright",
        );
}

struct Score {
    component: Entry,
    maximum: Prop<u8>,
}

filament::entry_builders!(Score);

impl Score {
    fn new(path: &str) -> Self {
        let component = CustomComponent::new("score", ())
            .method("scale", |context: Context, _: IgnoredAny| async move {
                Ok(context.get("scale"))
            });
        Self {
            component: Entry::custom(path, component),
            maximum: Prop::fixed(10),
        }
    }

    fn maximum(mut self, maximum: impl Into<Prop<u8>>) -> Self {
        self.maximum = maximum.into();
        self
    }
}

impl From<Score> for Component {
    fn from(score: Score) -> Self {
        score
            .component
            .props(move |context: Context| {
                let maximum = score.maximum.clone();
                async move {
                    Props::new()
                        .insert("passed", context.entry_value() == 4)
                        .prop("maximum", &maximum, &context)
                        .await
                }
            })
            .into()
    }
}

#[laravel::test]
async fn custom_entries_reuse_one_value_across_settings_and_keep_component_methods_and_children() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("scale").default("small")),
            Score::new("rating")
                .key("score")
                .schema([Text::new("Details")])
                .value(move |context: Context| {
                    counting.fetch_add(1, Ordering::SeqCst);
                    context.set("scale", "large");
                    async { Ok(Value::Null) }
                })
                .data(|_| async { Err(laravel::Error::msg("overridden data evaluated")) })
                .default(when(state("scale").is("large"), 8, 4))
                .maximum(when(state("scale").is("large"), 10, 5))
                .tooltip(|context: Context| async move {
                    Ok(format!("Score: {}", context.entry_value()))
                })
                .slot("afterContent", [Text::new("Verified")])
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.type", "score")
        .equals("page.schema.0.schema.1.props.passed", true)
        .equals("page.schema.0.schema.1.props.tooltip", "Score: 4")
        .equals("page.schema.0.schema.1.props.maximum", 5)
        .equals(
            "page.schema.0.schema.1.expressions",
            json!({"maximum": {"if": [
                {"eq": [{"state": "scale"}, {"value": "large"}]}, {"value": 10}, {"value": 5}
            ]}}),
        )
        .equals("page.schema.0.schema.1.schema.0.props.slot", "afterContent")
        .equals("page.schema.0.schema.1.schema.1.props.content", "Details");
    assert_eq!(calls.load(Ordering::SeqCst), 1);

    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.score",
            "scale",
            json!({}),
            json!({"scale": "large"}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["result"], "large");
}

#[laravel::test]
async fn large_integers_remain_numbers_in_callbacks_and_reach_the_browser_without_rounding() {
    let app = common::form_app(
        Form::new("settings").schema([
            TextEntry::new("identifier")
                .data(json!({"identifier": u64::MAX}))
                .tooltip(|context: Context| async move {
                    let number = context.entry_value().as_u64().expect("integer");
                    Ok(number.to_string())
                }),
            TextEntry::new("balance").default(i64::MIN),
            TextEntry::new("boundary").value(-9_007_199_254_740_991_i64),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", u64::MAX.to_string())
        .equals("page.schema.0.schema.0.props.tooltip", u64::MAX.to_string())
        .equals("page.schema.0.schema.1.props.value", i64::MIN.to_string())
        .equals(
            "page.schema.0.schema.2.props.value",
            -9_007_199_254_740_991_i64,
        );
}

#[laravel::test]
async fn value_expressions_stay_on_the_server_while_presentation_follows_the_form() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("mode").default("compact")),
            TextEntry::new("profile.displayName")
                .value(|_| async { Err(laravel::Error::msg("replaced value evaluated")) })
                .value(when(state("mode").is("compact"), "", "Customer"))
                .default("No customer")
                .label("   ")
                .placeholder("")
                .url("")
                .alignment(when(
                    state("mode").is("compact"),
                    Alignment::End,
                    Alignment::Center,
                ))
                .inline_label(true)
                .inline_label(false)
                .into(),
        ]),
    );

    app.get(PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.schema.1.props", json!({
            "label": "Display name", "value": "No customer", "alignment": "end", "hiddenLabel": false,
            "inlineLabel": false, "placeholder": null, "tooltip": null, "url": null, "openUrlInNewTab": false,
        }))
        .equals("page.schema.0.schema.1.expressions", json!({"alignment": {"if": [
            {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": "end"}, {"value": "center"}
        ]}}));
}

#[laravel::test]
async fn slots_and_bodies_inherit_the_owners_data_independently_and_forms_start_fresh() {
    let name = TextEntry::new("name");
    let visibility = name.clone();
    let slot = name.clone();
    let body = name.clone();
    let owner = name
        .clone()
        .visible(move |context: Context| {
            let visibility = visibility.clone();
            async move { Ok(visibility.resolve_value(&context).await? == "Ada") }
        })
        .slot("aboveLabel", [TextEntry::new("name")])
        .slot("belowContent", move |context: Context| {
            let slot = slot.clone();
            async move {
                assert!(context.entry_value().is_null());
                assert_eq!(slot.resolve_value(&context).await?, "Ada");
                Ok(Schema::new([TextEntry::new("name")]).entry_data_path("contact"))
            }
        })
        .schema(move |context: Context| {
            let body = body.clone();
            async move {
                assert_eq!(body.resolve_value(&context).await?, "Ada");
                Ok(Schema::new([TextEntry::new("name")])
                    .entry_data(json!({"office": {"name": "Bath"}}))
                    .entry_data_path("office")
                    .inline_label(false))
            }
        });
    let sibling = TextEntry::new("copy").value(move |context: Context| {
        let name = name.clone();
        async move { name.resolve_value(&context).await }
    });
    let schema = Schema::new([Section::new("Account").schema([
        Component::from(owner),
        sibling.into(),
        Form::new("edit").schema([TextEntry::new("name")]).into(),
        Form::new("contact")
            .submit_action_label(|context: Context| async move {
                let name = TextEntry::new("name").resolve_value(&context).await?;
                assert!(name.is_null());
                Ok("Save contact".to_owned())
            })
            .schema(Schema::new([TextEntry::new("name")]).entry_data(json!({"name": "Chris"})))
            .into(),
    ])])
    .entry_data(json!({"name": "Replaced"}))
    .entry_data(json!({"account": {"name": "Ada", "contact": {"name": "Bea"}}}))
    .entry_data_path("replaced")
    .entry_data_path("account")
    .inline_label(true);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").schema(schema)])]);

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", "Ada")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.value",
            "Ada",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.value",
            "Bea",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.inlineLabel",
            true,
        )
        .equals("page.schema.0.schema.0.schema.2.props.value", "Bath")
        .equals("page.schema.0.schema.0.schema.2.props.inlineLabel", false)
        .equals("page.schema.0.schema.1.props.value", "Ada")
        .equals("page.schema.0.schema.2.schema.0.props.value", Value::Null)
        .equals("page.schema.0.schema.2.schema.0.props.inlineLabel", false)
        .equals(
            "page.schema.0.schema.3.props.submitActionLabel",
            "Save contact",
        )
        .equals("page.schema.0.schema.3.schema.0.props.value", "Chris");
}

#[laravel::test]
async fn dynamic_item_schemas_select_their_own_relative_data_without_changing_the_form() {
    let contacts = Repeater::new("contacts").schema(|context: Context| async move {
        let index = context.item_index().expect("index");
        Ok(
            Schema::new([Section::new("Contact").schema([TextEntry::new("name")])])
                .entry_data_path(format!("contacts.{index}")),
        )
    });
    let schema = Schema::new([Component::from(contacts), TextEntry::new("name").into()])
        .entry_data(
            json!({"company": {"name": "Acme", "contacts": [{"name": "Ada"}, {"name": "Bea"}]}}),
        )
        .entry_data_path("company");
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"contacts": [{}, {}]})) })
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.props.value",
            "Ada",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.0.props.value",
            "Bea",
        )
        .equals("page.schema.0.schema.1.props.value", "Acme");
}

#[laravel::test]
async fn explicit_reads_use_the_callers_subject_but_not_its_display_value() {
    let contact = Subject::of::<Contact>().resolve_using(|_| async { Ok(Contact("Ada")) });
    let projection = TextEntry::new("contact")
        .subject(
            Subject::of::<Company>()
                .resolve_using(|_| async { Err::<Company, _>(laravel::abort(403)) }),
        )
        .value(|context: Context| async move {
            assert!(context.entry_value().is_null());
            Ok(json!(context.subject::<Contact>()?.expect("contact").0))
        });
    let label = TextEntry::new("plan")
        .value("Premium")
        .tooltip(move |context: Context| {
            let projection = projection.clone();
            async move {
                let contact = projection.resolve_value(&context).await?;
                assert_eq!(context.entry_value(), "Premium");
                Ok(contact.as_str().expect("name").to_owned())
            }
        });
    let app = common::form_app(Form::new("settings").subject(contact).schema([label]));
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.tooltip", "Ada");
}

#[laravel::test]
async fn item_guards_use_the_same_entry_data_when_rendering_and_handling_methods() {
    let allowed = |context: Context| async move {
        Ok(TextEntry::new("allowed").resolve_value(&context).await? == true)
    };
    let members = Repeater::new("members")
        .deletable(allowed)
        .duplicable(allowed)
        .schema(|context: Context| async move {
            let index = context.item_index().expect("index");
            Ok(Schema::new([TextInput::new("name")]).entry_data_path(format!("members.{index}")))
        });
    let schema = Schema::new([members])
        .entry_data(json!({"allowed": true, "members": [{"allowed": false}]}));
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"name": "Ada"}]})) })
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.deletable", false)
        .equals("page.schema.0.schema.0.schema.0.props.duplicable", false);
    for method in ["delete", "duplicate"] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.members",
                method,
                json!({"item": "0"}),
                json!({"members": ["0"], "members.0.name": "Ada"}),
            ))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn methods_and_partial_renders_use_the_current_child_schema_defaults() {
    let profile = Section::new("Profile").schema(|context: Context| async move {
        let card = CustomComponent::new("card", ()).key("profile").method(
            "read",
            |context: Context, _: IgnoredAny| async move {
                TextEntry::new("name").resolve_value(&context).await
            },
        );
        let name = Entry::custom("name", card).inline_label(false);
        Ok(
            Schema::new([name]).entry_data_path(if context.get("mode") == "work" {
                "company"
            } else {
                "personal"
            }),
        )
    });
    let schema = Schema::new([
        Component::from(TextInput::new("mode").live(true).renders_only(["profile"])),
        profile.into(),
    ])
    .entry_data(json!({"company": {"name": "Acme"}, "personal": {"name": "Ada"}}))
    .inline_label(true);
    let app = common::form_app(Form::new("settings").schema(schema));

    app.post(METHODS)
        .json(common::call(
            "settings.profile",
            "read",
            json!({}),
            json!({"mode": "work"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", "Acme");
    let response = app
        .post(METHODS)
        .json(common::update("mode", &json!({"mode": "home"})))
        .await
        .assert_ok()
        .json();
    let props = &response["nodes"]["settings.profile"]["props"];
    assert_eq!(props["value"], "Ada");
    assert_eq!(props["inlineLabel"], false);
}

#[laravel::test]
async fn missing_paths_never_fall_back_to_the_owner_and_hidden_entries_skip_their_data() {
    let company = Subject::of::<Company>().resolve_using(|_| async {
        Ok(Company {
            name: "Private",
            contact: "Ada",
        })
    });
    let schema = Schema::new([
        TextEntry::new("name").default("Missing"),
        TextEntry::new("secret")
            .hidden(|context: Context| async move { Ok(context.subject::<Company>()?.is_some()) })
            .data(|_| async { Err(laravel::Error::msg("hidden data evaluated")) }),
    ])
    .entry_data(json!({"name": "Root", "contact": null}))
    .entry_data_path("contact.address");
    let app = common::form_app(Form::new("settings").subject(company).schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", "Missing")
        .equals("page.schema.0.schema.1.hidden", true);
}

#[laravel::test]
async fn only_canonical_indices_select_list_items_but_object_keys_are_literal() {
    let schema = Schema::new([
        TextEntry::new("list.1"),
        TextEntry::new("list.01"),
        TextEntry::new("list.+1"),
        TextEntry::new("list.-0"),
        TextEntry::new("list.-1"),
        TextEntry::new("list.18446744073709551616"),
        TextEntry::new("map.01"),
        TextEntry::new("map.+1"),
    ])
    .entry_data(json!({"list": ["first", "second"], "map": {"01": "padded", "+1": "signed"}}));
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", "second")
        .equals("page.schema.0.schema.1.props.value", Value::Null)
        .equals("page.schema.0.schema.2.props.value", Value::Null)
        .equals("page.schema.0.schema.3.props.value", Value::Null)
        .equals("page.schema.0.schema.4.props.value", Value::Null)
        .equals("page.schema.0.schema.5.props.value", Value::Null)
        .equals("page.schema.0.schema.6.props.value", "padded")
        .equals("page.schema.0.schema.7.props.value", "signed");
}

#[laravel::test]
async fn unicode_whitespace_uses_the_default_without_trimming_nonblank_values() {
    let app = common::form_app(
        Form::new("settings").schema([
            TextEntry::new("name")
                .data(|_| async { Ok(json!({"name": "\u{2003}"})) })
                .default(|_| async { Ok(json!(" Ada ")) }),
            TextEntry::new("name").value("\t").default("\u{a0}"),
            TextEntry::new("name").value(" Bea ").default("Other"),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.value", " Ada ")
        .equals("page.schema.0.schema.1.props.value", Value::Null)
        .equals("page.schema.0.schema.2.props.value", " Bea ");
}

#[test]
fn names_and_prefixes_reject_blank_segments_and_generated_labels_must_not_be_blank() {
    for path in [
        "",
        "\u{2003}",
        ".name",
        "account.",
        "account..name",
        "account. .name",
    ] {
        assert!(catch_unwind(|| TextEntry::new(path)).is_err());
        assert!(catch_unwind(|| Schema::default().entry_data_path(path)).is_err());
    }
    assert!(catch_unwind(|| TextEntry::new("account.___")).is_err());
}

#[laravel::test]
async fn entries_reject_containers_and_custom_props_that_replace_the_displayed_value() {
    for entry in [
        Component::from(
            TextEntry::new("customer").data(json!({"customer": {"secret": "private"}})),
        ),
        TextEntry::new("customer")
            .default(json!(["private"]))
            .into(),
        Entry::custom(
            "customer",
            CustomComponent::new("card", json!({"value": 1})),
        )
        .into(),
    ] {
        let app = common::form_app(Form::new("settings").schema([entry]));
        app.get(PAGE).await.assert_server_error();
    }
}
