//! Entry state resolution, presentation and subject scopes.

use crate::common;

use std::panic::catch_unwind;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::{case, state, switch, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{ColorEntry, Entry, IconEntry, RepeatableEntry, TextEntry};
use filament::props::{Prop, Props};
use filament::schemas::{Component, CustomComponent, Method, Section, Text};
use filament::{Alignment, Context, Page, Panel, Schema, Subject};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Value;

use crate::common::{METHODS, PAGE};

#[test]
fn only_custom_entries_accept_custom_slot_positions() {
    let fields = || [TextInput::new("note").required(true)];
    assert!(catch_unwind(|| TextEntry::new("name").slot("header", fields())).is_err());
    assert!(catch_unwind(|| IconEntry::new("paid").slot("prefixActions", fields())).is_err());
    assert!(catch_unwind(|| ColorEntry::new("color").slot("prefixActions", fields())).is_err());
    assert!(
        catch_unwind(|| RepeatableEntry::new("teams").slot("prefixActions", fields())).is_err()
    );
    let _ = Entry::custom("score", CustomComponent::new("score", ())).slot("header", fields());
}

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
            .schema([Repeater::new("companies").record_identity(true).schema((
                TextInput::new("name").default("Editable"),
                Section::new("Company").subject(company).schema([
                    TextEntry::new("contact")
                        .subject(contact)
                        .state(|context: Context| async move {
                            let contact = context.subject::<Contact>()?.expect("contact");
                            Ok(json!(contact.0))
                        })
                        .tooltip(|context: Context| async move {
                            let company = context.parent_subject::<Company>()?.expect("company");
                            Ok(format!(
                                "{} at {}",
                                context.entry_state().as_str().expect("name"),
                                company.name
                            ))
                        }),
                    TextEntry::new("name").state(|context: Context| async move {
                        assert!(context.entry_state().is_null());
                        Ok(json!(context.subject::<Company>()?.expect("company").name))
                    }),
                ]),
            ))]),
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
            "page.schema.0.schema.0.schema.0.schema.1.schema.1.props.state",
            "Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.0.props.tooltip",
            "Bea at Bright",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.1.props.state",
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
                        .insert("passed", context.entry_state() == 4)
                        .prop("maximum", &maximum, &context)
                        .await
                }
            })
            .into()
    }
}

#[laravel::test]
async fn custom_entries_reuse_resolved_state_and_keep_component_methods_and_children() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("scale").default("small"),
            Score::new("rating")
                .key("score")
                .schema([Text::new("Details")])
                .state(move |context: Context| {
                    counting.fetch_add(1, Ordering::SeqCst);
                    context.set("scale", "large");
                    async { Ok(Value::Null) }
                })
                .default(when(state("scale").is("large"), 8, 4))
                .maximum(when(state("scale").is("large"), 10, 5))
                .tooltip(|context: Context| async move {
                    Ok(format!("Score: {}", context.entry_state()))
                })
                .slot("afterContent", [Text::new("Verified")]),
        )),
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
            json!({
                "state": {"entryState": [{"value": null}, {"if": [
                    {"eq": [{"state": "scale"}, {"value": "large"}]}, {"value": 8}, {"value": 4}
                ]}]},
                "maximum": {"if": [
                    {"eq": [{"state": "scale"}, {"value": "large"}]}, {"value": 10}, {"value": 5}
                ]}
            }),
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
    let schema = Schema::new([
        TextEntry::new("identifier").tooltip(|context: Context| async move {
            let number = context.entry_state().as_u64().expect("integer");
            Ok(number.to_string())
        }),
        TextEntry::new("balance").default(i64::MIN),
        TextEntry::new("boundary").state(-9_007_199_254_740_991_i64),
    ])
    .subject(json!({"identifier": u64::MAX}));
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", u64::MAX.to_string())
        .equals("page.schema.0.schema.0.props.tooltip", u64::MAX.to_string())
        .equals("page.schema.0.schema.1.props.state", i64::MIN.to_string())
        .equals(
            "page.schema.0.schema.2.props.state",
            -9_007_199_254_740_991_i64,
        );
}

#[laravel::test]
async fn entry_state_and_presentation_expressions_follow_the_form() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode").default("compact"),
            TextEntry::new("profile.displayName")
                .state(|_| async { Err(laravel::Error::msg("replaced state evaluated")) })
                .state(when(state("mode").is("compact"), "", "Customer"))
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
                .inline_label(false),
        )),
    );

    app.get(PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.schema.1.props", json!({
            "label": "Display name", "state": "No customer", "alignment": "end", "hiddenLabel": false,
            "inlineLabel": false, "placeholder": null, "tooltip": null, "url": null, "openUrlInNewTab": false,
        }))
        .equals("page.schema.0.schema.1.expressions", json!({
            "state": {"entryState": [{"if": [
                {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": null}, {"value": "Customer"}
            ]}, {"value": "No customer"}]},
            "alignment": {"if": [
                {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": "end"}, {"value": "center"}
            ]}
        }));
}

#[laravel::test]
async fn scoped_entry_expressions_normalize_only_result_literals_and_keep_callbacks_typed() {
    let preview = Section::new("Preview").state_path("profile").schema((
        TextInput::new("code").default("A"),
        TextEntry::new("identifier")
            .state(when(
                state("code").is(" "),
                json!(u64::MAX),
                json!("\u{2003}"),
            ))
            .default(switch(
                state("code"),
                json!(""),
                [
                    case("A", json!(i64::MIN)),
                    case(" ", json!(false)),
                    case(u64::MAX, json!(0)),
                ],
            ))
            .tooltip(|context: Context| async move {
                Ok(context.entry_state().as_i64().expect("integer").to_string())
            }),
    ));
    let app = common::form_app(Form::new("settings").schema([preview]));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.props.state", i64::MIN.to_string())
        .equals("page.schema.0.schema.0.schema.1.props.tooltip", i64::MIN.to_string())
        .equals(
            "page.schema.0.schema.0.schema.1.expressions.state",
            json!({"entryState": [
                {"if": [
                    {"eq": [{"state": "profile.code"}, {"value": " "}]},
                    {"value": u64::MAX.to_string()}, {"value": null}
                ]},
                {
                    "switch": {"state": "profile.code"},
                    "cases": [["A", {"value": i64::MIN.to_string()}], [" ", {"value": false}], [u64::MAX, {"value": 0}]],
                    "otherwise": {"value": null}
                }
            ]}),
        );
}

#[laravel::test]
async fn only_blank_static_sources_send_a_default_expression() {
    let fallback = when(state("city").is("Bath"), "West", "Other");
    let schema = Schema::new((
        TextInput::new("city").default("Bath"),
        TextEntry::new("region").default(fallback.clone()),
        TextEntry::new("region")
            .state("\t")
            .default(fallback.clone()),
        TextEntry::new("office").default(fallback.clone()),
        TextEntry::new("region")
            .state(false)
            .default(fallback.clone()),
        TextEntry::new("region")
            .state(|_| async { Ok(json!(0)) })
            .default(fallback),
    ))
    .subject(json!({"region": "  ", "office": "London", "secret": "Private"}));
    let app = common::form_app(Form::new("settings").schema(schema));
    let expression = json!({"entryState": [{"value": null}, {"if": [
        {"eq": [{"state": "city"}, {"value": "Bath"}]}, {"value": "West"}, {"value": "Other"}
    ]}]});

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.state", "West")
        .equals("page.schema.0.schema.1.expressions.state", &expression)
        .equals("page.schema.0.schema.2.expressions.state", &expression)
        .equals("page.schema.0.schema.3.props.state", "London")
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.state", false)
        .missing("page.schema.0.schema.4.expressions")
        .equals("page.schema.0.schema.5.props.state", 0)
        .missing("page.schema.0.schema.5.expressions");
}

#[laravel::test]
async fn slots_and_bodies_inherit_the_owners_subject_independently_and_forms_start_fresh() {
    let name = TextEntry::new("name");
    let visibility = name.clone();
    let slot = name.clone();
    let body = name.clone();
    let owner = name
        .clone()
        .visible(move |context: Context| {
            let visibility = visibility.clone();
            async move { Ok(visibility.resolve_state(&context).await? == "Ada") }
        })
        .slot("aboveLabel", [TextEntry::new("name")])
        .slot("belowContent", move |context: Context| {
            let slot = slot.clone();
            async move {
                assert!(context.entry_state().is_null());
                assert_eq!(slot.resolve_state(&context).await?, "Ada");
                Ok(Schema::new([TextEntry::new("contact.name")]))
            }
        })
        .schema(move |context: Context| {
            let body = body.clone();
            async move {
                assert_eq!(body.resolve_state(&context).await?, "Ada");
                Ok(Schema::new([TextEntry::new("office.name")])
                    .subject(json!({"office": {"name": "Bath"}}))
                    .inline_label(false))
            }
        });
    let sibling = TextEntry::new("copy").state(move |context: Context| {
        let name = name.clone();
        async move { name.resolve_state(&context).await }
    });
    let schema = Schema::new([Section::new("Account").state_path("account").schema((
        owner,
        sibling,
        Form::new("edit").schema([TextEntry::new("name")]),
        Form::new("contact")
            .submit_action_label(|context: Context| async move {
                let name = TextEntry::new("name").resolve_state(&context).await?;
                assert!(name.is_null());
                Ok("Save contact".to_owned())
            })
            .schema(Schema::new([TextEntry::new("name")]).subject(json!({"name": "Chris"}))),
    ))])
    .subject(
        Subject::of::<Value>().resolve_using(|_| async { Err::<Value, _>(laravel::abort(403)) }),
    )
    .subject(json!({"account": {
        "name": "Ada",
        "aboveLabel": {"name": "Alex"},
        "belowContent": {"contact": {"name": "Bea"}}
    }}))
    .inline_label(true);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(schema)])]);

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", "Ada")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.state",
            "Alex",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.state",
            "Bea",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.inlineLabel",
            true,
        )
        .equals("page.schema.0.schema.0.schema.2.props.state", "Bath")
        .equals("page.schema.0.schema.0.schema.2.props.inlineLabel", false)
        .equals("page.schema.0.schema.1.props.state", "Ada")
        .equals("page.schema.0.schema.2.schema.0.props.state", Value::Null)
        .equals("page.schema.0.schema.2.schema.0.props.inlineLabel", false)
        .equals(
            "page.schema.0.schema.3.props.submitActionLabel",
            "Save contact",
        )
        .equals("page.schema.0.schema.3.schema.0.props.state", "Chris");
}

#[laravel::test]
async fn layouts_nest_subject_lookups_until_a_component_or_schema_binds_its_own_subject() {
    let company = Subject::of::<Company>().resolve_using(|context: Context| async move {
        assert_eq!(context.subject::<Value>()?.expect("parent")["name"], "Root");
        Ok(Company {
            name: "Acme",
            contact: "Ada",
        })
    });
    let contact = Subject::of::<Value>().resolve_using(|context: Context| async move {
        let company = context.subject::<Company>()?.expect("company");
        Ok(json!({"address": {"name": company.contact}}))
    });
    let card = Section::new("Contact")
        .state_path("contact")
        .subject(contact)
        .schema([Section::new("Address").state_path("address").schema((
            TextInput::new("name").default("Editable"),
            TextEntry::new("name").tooltip(|context: Context| async move {
                Ok(context
                    .parent_subject::<Company>()?
                    .expect("company")
                    .name
                    .to_owned())
            }),
            TextEntry::new("name").subject(json!({"name": "Bea"})),
            TextEntry::new("name").without_subject(),
        ))]);
    let schema = Schema::new([Section::new("Company")
        .state_path("company")
        .schema(Schema::new((TextEntry::new("name"), card)).subject(company))]);
    let app = common::form_app(
        Form::new("settings")
            .subject(json!({"name": "Root"}))
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({"company.contact.address.name": "Editable"}),
        )
        .equals("page.schema.0.schema.0.schema.0.props.state", Value::Null)
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.1.props.state",
            "Ada",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.1.props.tooltip",
            "Acme",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.2.props.state",
            "Bea",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.3.props.state",
            Value::Null,
        );
}

#[laravel::test]
async fn schema_subjects_reset_inherited_previews_but_keep_explicit_previews_at_the_field_path() {
    let snapshot =
        Schema::new([TextEntry::new("office.city")]).subject(json!({"office": {"city": "York"}}));
    let original = Schema::new([TextEntry::new("city")]).from_state(false);
    let alternate = Schema::new([
        TextEntry::new("city").tooltip(|context: Context| async move {
            let subject = context.subject::<Value>()?.expect("subject");
            Ok(subject["city"].as_str().expect("city").to_owned())
        }),
    ])
    .from_state(true)
    .subject(json!({"city": "Leeds"}));
    let preview = Schema::new((
        TextEntry::new("city"),
        Section::new("Snapshot").schema(snapshot),
        Section::new("Original")
            .state_path("office")
            .schema(original),
        Section::new("Alternate").schema(alternate),
    ))
    .subject(json!({"city": "Other", "office": {"city": "Bristol"}}))
    .from_state(true);
    let schema = Schema::new((
        TextInput::new("address.city").default("Bath"),
        Section::new("Preview")
            .state_path("address")
            .schema(preview),
        TextEntry::new("city"),
    ))
    .subject(json!({"city": "London"}))
    .inline_label(true);
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.0.props.state", "Bath")
        .equals("page.schema.0.schema.1.schema.0.props.inlineLabel", true)
        .equals(
            "page.schema.0.schema.1.schema.0.expressions.state",
            json!({"entryState": [{"state": "address.city"}, {"value": null}]}),
        )
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.props.state",
            "York",
        )
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.props.inlineLabel",
            true,
        )
        .missing("page.schema.0.schema.1.schema.1.schema.0.expressions")
        .equals(
            "page.schema.0.schema.1.schema.2.schema.0.props.state",
            "Bristol",
        )
        .missing("page.schema.0.schema.1.schema.2.schema.0.expressions")
        .equals(
            "page.schema.0.schema.1.schema.3.schema.0.props.state",
            "Bath",
        )
        .equals(
            "page.schema.0.schema.1.schema.3.schema.0.props.tooltip",
            "Leeds",
        )
        .equals("page.schema.0.schema.2.props.state", "London");
}

#[laravel::test]
async fn state_entries_use_the_full_layout_and_slot_containers_inside_each_item() {
    let contact = Section::new("Contact")
        .state_path("profile")
        .after_header((
            TextInput::new("address.city").default("London"),
            TextEntry::new("address.city"),
        ))
        .schema(Schema::new((
            TextInput::new("address.office.city"),
            TextEntry::new("address.office.city")
                .default("Unknown")
                .tooltip(|context: Context| async move {
                    let city = TextEntry::new("address.office.city")
                        .resolve_state(&context)
                        .await?;
                    assert_eq!(&city, context.entry_state());
                    Ok(city.as_str().expect("city").to_owned())
                }),
        )));
    let schema = Schema::new([Repeater::new("contacts").schema([contact])]).from_state(true);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({"contacts": {"lead": {"profile": {"address": {"office": {"city": "Bath"}}}}}}))
            })
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.schema.1.props.state",
            "London",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.schema.1.expressions.state",
            json!({"entryState": [
                {"state": "contacts.lead.profile.afterHeader.address.city"}, {"value": null}
            ]}),
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.2.props.tooltip",
            "Bath",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.2.expressions.state",
            json!({"entryState": [
                {"state": "contacts.lead.profile.address.office.city"}, {"value": "Unknown"}
            ]}),
        );
}

#[laravel::test]
async fn state_entries_treat_withheld_undeclared_and_non_scalar_fields_as_absent() {
    let schema = Schema::new((
        TextInput::new("secret").hidden(true).default("Private"),
        Repeater::new("members").schema([TextInput::new("name")]),
        TextEntry::new("secret")
            .default(u64::MAX)
            .tooltip(|context: Context| async move {
                Ok(context.entry_state().as_u64().expect("integer").to_string())
            }),
        TextEntry::new("members").default(false),
        TextEntry::new("missing").default("\u{2003}"),
    ))
    .from_state(true);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({"missing": "Undeclared", "members": [{"name": "Ada"}]}))
            })
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({"members": ["0"], "members.0.name": "Ada"}),
        )
        .equals("page.schema.0.schema.2.props.state", u64::MAX.to_string())
        .equals("page.schema.0.schema.2.props.tooltip", u64::MAX.to_string())
        .equals(
            "page.schema.0.schema.2.expressions.state",
            json!({"entryState": [{"state": "secret"}, {"value": u64::MAX.to_string()}]}),
        )
        .equals("page.schema.0.schema.3.props.state", false)
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.state", Value::Null)
        .missing("page.schema.0.schema.4.expressions");
}

#[laravel::test]
async fn expressions_read_rendered_item_selectors_but_direct_previews_only_read_fields() {
    let schema = Schema::new((
        Repeater::new("notes").record_identity(true).schema([
            TextEntry::new("_record").default("Missing"),
            TextEntry::new("status").state(when(state("_record").is(7), "Existing", "New")),
            TextEntry::new("private").state(state("private").is_filled()),
        ]),
        Repeater::new("private").record_identity(true).hidden(true),
        TextEntry::new("withheld").state(state("private.0._record").is_filled()),
        TextEntry::new("container").state(state("notes.lead").is_filled()),
        Repeater::new("private").key("plain"),
        TextInput::new("trigger").live(true),
    ))
    .from_state(true);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({
                    "notes": {"lead": {"_record": 7, "private": "secret"}, "new": {}},
                    "private": [{"_record": 9}]
                }))
            })
            .schema(schema),
    );
    let mut values = json!({
        "notes": ["lead", "new"], "notes.lead._record": 7, "notes.new._record": null,
        "private": ["0"], "trigger": ""
    });

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.state", &values)
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.state",
            "Missing",
        )
        .missing("page.schema.0.schema.0.schema.0.schema.0.expressions")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.props.state",
            "Existing",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.expressions.state.entryState.0.if.0.eq.0.state",
            "notes.lead._record",
        )
        .equals("page.schema.0.schema.0.schema.0.schema.2.props.state", false)
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.props.state",
            "New",
        )
        .equals("page.schema.0.schema.2.props.state", false)
        .equals("page.schema.0.schema.3.props.state", false);

    values["trigger"] = json!("edit");
    let response = app
        .post(METHODS)
        .json(common::update("trigger", &values))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
    assert_eq!(response["schema"][2]["props"]["state"], false);
}

#[laravel::test]
async fn previews_do_not_read_raw_state_during_schema_or_visibility_resolution() {
    let details = |context: Context| async move {
        let city = TextEntry::new("city").resolve_state(&context).await?;
        Ok(Schema::new([Text::new(
            city.as_str().unwrap_or("Pending").to_owned(),
        )]))
    };
    let schema = Schema::new((
        Section::new("Before").schema(details),
        TextInput::new("city"),
        TextInput::new("secret").hidden(true),
        Section::new("After").schema(details),
        TextInput::new("district").visible(|context: Context| async move {
            Ok(!TextEntry::new("secret")
                .resolve_state(&context)
                .await?
                .is_null())
        }),
        TextEntry::new("city"),
    ))
    .from_state(true);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"city": "Bath", "secret": "Private"})) })
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.content", "Pending")
        .equals("page.schema.0.schema.3.schema.0.props.content", "Pending")
        .equals("page.schema.0.schema.4.hidden", true)
        .equals("page.schema.0.schema.5.props.state", "Bath");
}

#[laravel::test]
async fn state_entries_send_expression_defaults_but_keep_callback_defaults_lazy_and_server_only() {
    let schema = Schema::new((
        TextInput::new("city").default("Bath"),
        TextInput::new("region").default("\u{2003}"),
        TextEntry::new("city")
            .state(Value::Null)
            .default("Original"),
        TextEntry::new("city")
            .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) }),
        TextEntry::new("region").default(when(state("city").is("Bath"), "West", "Other")),
        TextEntry::new("region").default(|_| async { Ok(json!("South")) }),
        TextEntry::new("region")
            .state(when(state("city").is("Bath"), "West", ""))
            .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) }),
    ))
    .from_state(true);
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.2.props.state", "Original")
        .missing("page.schema.0.schema.2.expressions")
        .equals("page.schema.0.schema.3.props.state", "Bath")
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.state", "West")
        .equals(
            "page.schema.0.schema.4.expressions.state",
            json!({"entryState": [{"state": "region"}, {"if": [
                {"eq": [{"state": "city"}, {"value": "Bath"}]}, {"value": "West"}, {"value": "Other"}
            ]}]}),
        )
        .equals("page.schema.0.schema.5.props.state", "South")
        .missing("page.schema.0.schema.5.expressions")
        .equals("page.schema.0.schema.6.props.state", "West")
        .missing("page.schema.0.schema.6.expressions");
}

#[laravel::test]
async fn repeater_keys_only_select_form_state_and_never_index_an_inherited_subject() {
    let summary = CustomComponent::new("summary", ()).key("summary").method(
        "read",
        |context: Context, _: IgnoredAny| async move {
            TextEntry::new("name").resolve_state(&context).await
        },
    );
    let contacts = Repeater::new("contacts").schema([Section::new("Profile")
        .state_path("profile")
        .schema([summary])]);
    let schema = Schema::new([Section::new("Company")
        .state_path("company")
        .schema([contacts])])
    .subject(json!({"company": {
        "profile": {"name": "Acme"},
        "contacts": {"other": {"profile": {"name": "Private"}}}
    }}));
    let app = common::form_app(Form::new("settings").schema(schema));

    app.post(METHODS)
        .json(common::call(
            "settings.contacts.other.summary",
            "read",
            json!({}),
            json!({"company.contacts": ["other"]}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", "Acme");
}

#[laravel::test]
async fn dynamic_item_schemas_select_their_own_subject_without_changing_the_form() {
    let contacts = Repeater::new("contacts").schema(|context: Context| async move {
        let index = context.item_index().expect("index");
        let company = context.subject::<Value>()?.expect("company");
        Ok(
            Schema::new([Section::new("Contact").schema([TextEntry::new("name")])])
                .subject(company["contacts"][index].clone()),
        )
    });
    let schema = Schema::new((contacts, TextEntry::new("name")))
        .subject(json!({"name": "Acme", "contacts": [{"name": "Ada"}, {"name": "Bea"}]}));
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
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.props.state",
            "Ada",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.0.props.state",
            "Bea",
        )
        .equals("page.schema.0.schema.1.props.state", "Acme");
}

#[laravel::test]
async fn explicit_reads_use_the_callers_subject_but_not_its_entry_state() {
    let contact = Subject::of::<Contact>().resolve_using(|_| async { Ok(Contact("Ada")) });
    let projection = TextEntry::new("contact")
        .subject(
            Subject::of::<Company>()
                .resolve_using(|_| async { Err::<Company, _>(laravel::abort(403)) }),
        )
        .state(|context: Context| async move {
            assert!(context.entry_state().is_null());
            Ok(json!(context.subject::<Contact>()?.expect("contact").0))
        });
    let label = TextEntry::new("plan")
        .state("Premium")
        .tooltip(move |context: Context| {
            let projection = projection.clone();
            async move {
                let contact = projection.resolve_state(&context).await?;
                assert_eq!(context.entry_state(), "Premium");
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
async fn item_guards_use_the_same_schema_subject_when_rendering_and_handling_methods() {
    let allowed = |context: Context| async move {
        assert_eq!(
            context.parent_subject::<Value>()?.expect("parent")["allowed"],
            true
        );
        let allowed = TextEntry::new("permissions.allowed")
            .resolve_state(&context)
            .await?;
        Ok(allowed.as_bool().expect("permission"))
    };
    let member = Subject::of::<Value>().resolve_using(|context: Context| async move {
        let index = context.item_index().expect("index");
        let parent = context.subject::<Value>()?.expect("members");
        Ok(parent["members"][index].clone())
    });
    let members = Repeater::new("members")
        .deletable(allowed)
        .cloneable(allowed)
        .delete_action(|context: Context, action: Action| async move {
            let name = TextEntry::new("name").resolve_state(&context).await?;
            Ok(action.label(format!("Remove {}", name.as_str().expect("member"))))
        })
        .schema(Schema::new([TextInput::new("name")]).subject(member));
    let schema = Schema::new([members]).subject(json!({
        "allowed": true, "members": [{"name": "Ada Lovelace", "permissions": {"allowed": false}}]
    }));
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
        .equals("page.schema.0.schema.0.schema.0.props.cloneable", false)
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.props.label",
            "Remove Ada Lovelace",
        );
    for (component, method) in [
        ("settings.members", "delete"),
        ("settings.members", "clone"),
        ("settings.members.0.@deleteButton.button", "action"),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(
                component,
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
                TextEntry::new("name").resolve_state(&context).await
            },
        );
        let name = Entry::custom("name", card).inline_label(false);
        let subject = context.subject::<Value>()?.expect("profiles");
        let profile = if context.get("mode") == "work" {
            "company"
        } else {
            "personal"
        };
        Ok(Schema::new([name]).subject(subject[profile].clone()))
    });
    let schema = Schema::new((
        TextInput::new("mode")
            .live(true)
            .partially_render_components_after_state_updated(["profile"]),
        profile,
    ))
    .subject(json!({"company": {"name": "Acme"}, "personal": {"name": "Ada"}}))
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
    assert_eq!(props["state"], "Ada");
    assert_eq!(props["inlineLabel"], false);
}

#[laravel::test]
async fn type_only_children_read_the_current_dynamic_schema_subject_after_a_hook() {
    let profile = Section::new("Profile").schema(|context: Context| async move {
        let contact = TextEntry::new("contact")
            .subject(Subject::of::<Contact>())
            .state(|context: Context| async move {
                Ok(context.parent_subject::<Value>()?.expect("profile")["name"].clone())
            });
        Ok(Schema::new([contact]).subject(json!({"name": context.get("name")})))
    });
    let name =
        TextInput::new("name")
            .live(true)
            .after_state_updated(|context: Context| async move {
                context.set("name", "Bea");
                Ok(())
            });
    let app = common::form_app(Form::new("settings").schema((name, profile)));

    app.post(METHODS)
        .json(common::update("name", &json!({"name": "Ada"})))
        .await
        .assert_ok()
        .assert_json_path("schema.1.schema.0.props.state", "Bea");
}

#[laravel::test]
async fn type_only_schema_replacements_stay_in_their_original_state_container() {
    let profile = Section::new("Profile").schema(|context: Context| async move {
        let path = if context.get("mode") == "work" {
            "work"
        } else {
            "home"
        };
        let choose = CustomComponent::new("card", ()).key("choose").write_method(
            "select",
            |context: Context, arguments: Value| async move {
                context.set("/mode", arguments["mode"].clone());
                context.replace_subject(Contact("Ada"))
            },
        );
        let name = TextEntry::new("name").state(|context: Context| async move {
            Ok(json!(
                context.subject::<Contact>()?.map(|contact| contact.0)
            ))
        });
        let schema = Schema::new((choose, name)).subject(Subject::of::<Contact>());
        Ok([Section::new("Contact")
            .key("contact")
            .state_path(path)
            .schema(schema)])
    });
    let app = common::form_app(Form::new("settings").schema((TextInput::new("mode"), profile)));

    for (mode, expected) in [("home", json!("Ada")), ("work", Value::Null)] {
        app.post(METHODS)
            .json(common::call(
                "settings.contact.choose",
                "select",
                json!({"mode": mode}),
                json!({"mode": "home"}),
            ))
            .await
            .assert_ok()
            .assert_json_path("schema.1.schema.0.schema.1.props.state", expected);
    }
}

#[laravel::test]
async fn missing_paths_never_fall_back_to_the_owner_and_hidden_entries_skip_state_resolution() {
    let company = Subject::of::<Company>().resolve_using(|_| async {
        Ok(Company {
            name: "Private",
            contact: "Ada",
        })
    });
    let schema =
        Schema::new([
            TextEntry::new("contact.address.name").default("Missing"),
            TextEntry::new("secret")
                .hidden(|context: Context| async move {
                    Ok(context.parent_subject::<Company>()?.is_some())
                })
                .state(|_| async { Err(laravel::Error::msg("hidden state evaluated")) }),
        ])
        .subject(json!({"name": "Root", "contact": null}));
    let app = common::form_app(Form::new("settings").subject(company).schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", "Missing")
        .equals("page.schema.0.schema.1.hidden", true);
}

#[laravel::test]
async fn only_canonical_indices_select_list_items_but_object_keys_are_literal() {
    let schema = Schema::new(vec![
        TextEntry::new("list.1"),
        TextEntry::new("list.01"),
        TextEntry::new("list.+1"),
        TextEntry::new("list.-0"),
        TextEntry::new("list.-1"),
        TextEntry::new("list.18446744073709551616"),
        TextEntry::new("map.01"),
        TextEntry::new("map.+1"),
    ])
    .subject(json!({"list": ["first", "second"], "map": {"01": "padded", "+1": "signed"}}));
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", "second")
        .equals("page.schema.0.schema.1.props.state", Value::Null)
        .equals("page.schema.0.schema.2.props.state", Value::Null)
        .equals("page.schema.0.schema.3.props.state", Value::Null)
        .equals("page.schema.0.schema.4.props.state", Value::Null)
        .equals("page.schema.0.schema.5.props.state", Value::Null)
        .equals("page.schema.0.schema.6.props.state", "padded")
        .equals("page.schema.0.schema.7.props.state", "signed");
}

#[laravel::test]
async fn unicode_whitespace_uses_the_default_without_trimming_nonblank_values() {
    let schema = Schema::new([
        TextEntry::new("name").default(|_| async { Ok(json!(" Ada ")) }),
        TextEntry::new("name").state("\t").default("\u{a0}"),
        TextEntry::new("name").state(" Bea ").default("Other"),
    ])
    .subject(json!({"name": "\u{2003}"}));
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", " Ada ")
        .equals("page.schema.0.schema.1.props.state", Value::Null)
        .equals("page.schema.0.schema.2.props.state", " Bea ");
}

#[test]
fn names_reject_blank_segments_and_generated_labels_must_not_be_blank() {
    for path in [
        "",
        "\u{2003}",
        ".name",
        "account.",
        "account..name",
        "account. .name",
    ] {
        assert!(catch_unwind(|| TextEntry::new(path)).is_err());
    }
    assert!(catch_unwind(|| TextEntry::new("account.___")).is_err());
}

#[laravel::test]
async fn entries_reject_containers_and_custom_props_that_replace_the_entry_state() {
    for schema in [
        Schema::new([TextEntry::new("customer")])
            .subject(json!({"customer": {"secret": "private"}})),
        Schema::new([TextEntry::new("customer").default(json!([{"secret": "private"}]))]),
        Schema::new([IconEntry::new("customer").state(json!({"secret": "private"}))]),
        Schema::new([IconEntry::new("checks").default(json!([[false]]))]),
        Schema::new([ColorEntry::new("palette").state(json!([{"secret": "private"}]))]),
        Schema::new([TextEntry::new("customer").state(when(
            state("show").is_true(),
            json!({"secret": "private"}),
            json!("Guest"),
        ))]),
        Schema::new([TextEntry::new("customer")
            .state(state("show").is_true())
            .default(switch(
                state("mode"),
                json!("Guest"),
                [case("all", json!(["private"]))],
            ))]),
        Schema::new([Entry::custom(
            "customer",
            CustomComponent::new("card", json!({"state": 1})),
        )]),
    ] {
        let app = common::form_app(Form::new("settings").schema(schema));
        app.get(PAGE).await.assert_server_error();
    }
}

#[laravel::test]
async fn a_keyed_entry_keys_its_action_slots_by_its_key_and_a_plain_entry_sends_no_wrapper_props() {
    let schema =
        Schema::new([
            TextEntry::new("name")
                .key("person")
                .hint_action(Action::new("copy"))
                .action(Action::new("edit").action(Method::new(
                    |_: Context, _: IgnoredAny| async { Ok("Edited") },
                ))),
            TextEntry::new("nickname"),
        ])
        .subject(json!({ "name": "Ada" }));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(schema)])]);

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let entries = page.prop("page.schema").unwrap();
    let keys: Vec<&Value> = entries[0]["schema"]
        .as_array()
        .expect("slots")
        .iter()
        .map(|slot| &slot["key"])
        .collect();
    assert_eq!(
        keys,
        [&json!("person.@hintActions"), &json!("person.@action")]
    );
    for prop in [
        "helperText",
        "hint",
        "hintIcon",
        "hintIconTooltip",
        "hintColor",
        "emptyTooltip",
        "extraAttributes",
        "extraEntryWrapperAttributes",
    ] {
        assert!(entries[1]["props"].get(prop).is_none(), "{prop} is sent");
    }
    assert!(entries[1].get("schema").is_none());

    let result = app
        .post(METHODS)
        .json(json!({ "component": "person.@action.edit", "method": "action" }))
        .await
        .assert_ok()
        .json();
    assert_eq!(result, json!({ "result": "Edited" }));
}

#[test]
fn extra_attributes_reject_json_that_isnt_an_object() {
    let error = catch_unwind(|| TextEntry::new("slug").extra_attributes(json!(["title"])))
        .expect_err("a JSON list is rejected");

    assert_eq!(
        error.downcast_ref::<&str>(),
        Some(&"HTML attributes must be a JSON object")
    );
}
