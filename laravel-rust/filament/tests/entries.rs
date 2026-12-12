//! Entry value resolution, presentation and subject scopes.

mod common;

use std::panic::catch_unwind;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{case, state, switch, when};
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
            json!({
                "value": {"entryValue": [{"value": null}, {"if": [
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
            let number = context.entry_value().as_u64().expect("integer");
            Ok(number.to_string())
        }),
        TextEntry::new("balance").default(i64::MIN),
        TextEntry::new("boundary").value(-9_007_199_254_740_991_i64),
    ])
    .data(json!({"identifier": u64::MAX}));
    let app = common::form_app(Form::new("settings").schema(schema));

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
async fn value_and_presentation_expressions_follow_the_form() {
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
        .equals("page.schema.0.schema.1.expressions", json!({
            "value": {"entryValue": [{"if": [
                {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": null}, {"value": "Customer"}
            ]}, {"value": "No customer"}]},
            "alignment": {"if": [
                {"eq": [{"state": "mode"}, {"value": "compact"}]}, {"value": "end"}, {"value": "center"}
            ]}
        }));
}

#[laravel::test]
async fn scoped_entry_expressions_normalize_only_result_literals_and_keep_callbacks_typed() {
    let preview = Section::new("Preview").state_path("profile").schema([
        Component::from(TextInput::new("code").default("A")),
        TextEntry::new("identifier")
            .value(when(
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
                Ok(context.entry_value().as_i64().expect("integer").to_string())
            })
            .into(),
    ]);
    let app = common::form_app(Form::new("settings").schema([preview]));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.props.value", i64::MIN.to_string())
        .equals("page.schema.0.schema.0.schema.1.props.tooltip", i64::MIN.to_string())
        .equals(
            "page.schema.0.schema.0.schema.1.expressions.value",
            json!({"entryValue": [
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
    let schema = Schema::new([
        Component::from(TextInput::new("city").default("Bath")),
        TextEntry::new("region").default(fallback.clone()).into(),
        TextEntry::new("region")
            .value("\t")
            .default(fallback.clone())
            .into(),
        TextEntry::new("office").default(fallback.clone()).into(),
        TextEntry::new("region")
            .value(false)
            .default(fallback.clone())
            .into(),
        TextEntry::new("region")
            .value(|_| async { Ok(json!(0)) })
            .default(fallback)
            .into(),
    ])
    .data(json!({"region": "  ", "office": "London", "secret": "Private"}));
    let app = common::form_app(Form::new("settings").schema(schema));
    let expression = json!({"entryValue": [{"value": null}, {"if": [
        {"eq": [{"state": "city"}, {"value": "Bath"}]}, {"value": "West"}, {"value": "Other"}
    ]}]});

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.value", "West")
        .equals("page.schema.0.schema.1.expressions.value", &expression)
        .equals("page.schema.0.schema.2.expressions.value", &expression)
        .equals("page.schema.0.schema.3.props.value", "London")
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.value", false)
        .missing("page.schema.0.schema.4.expressions")
        .equals("page.schema.0.schema.5.props.value", 0)
        .missing("page.schema.0.schema.5.expressions");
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
                Ok(Schema::new([TextEntry::new("name")]).data_path("contact"))
            }
        })
        .schema(move |context: Context| {
            let body = body.clone();
            async move {
                assert_eq!(body.resolve_value(&context).await?, "Ada");
                Ok(Schema::new([TextEntry::new("name")])
                    .data(json!({"office": {"name": "Bath"}}))
                    .data_path("office")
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
            .schema(Schema::new([TextEntry::new("name")]).data(json!({"name": "Chris"})))
            .into(),
    ])])
    .data(json!({"name": "Replaced"}))
    .data(json!({"account": {"name": "Ada", "contact": {"name": "Bea"}}}))
    .data_path("replaced")
    .data_path("account")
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
async fn switching_sources_replaces_the_inherited_prefix_but_keeps_local_paths_and_inline_labels() {
    let snapshot = Schema::new([TextEntry::new("city")])
        .data_path("office")
        .from_state(true)
        .data(json!({"office": {"city": "York"}}));
    let original = Schema::new([
        TextEntry::new("city"),
        TextEntry::new("city").value(|context: Context| async move {
            Ok(json!(context.subject::<Contact>()?.expect("contact").0))
        }),
    ])
    .data(json!({"city": "Replaced"}))
    .from_state(false);
    let preview = Schema::new([
        Component::from(TextEntry::new("city")),
        Section::new("Snapshot").schema(snapshot).into(),
        Section::new("Original").schema(original).into(),
    ])
    .data_path("address")
    .data(json!({"address": {"city": "Replaced"}}))
    .from_state(true);
    let schema = Schema::new([
        Component::from(TextInput::new("address.city").default("Bath")),
        Section::new("Preview").schema(preview).into(),
        TextEntry::new("city").into(),
    ])
    .data(json!({"company": {"city": "London"}}))
    .data_path("company")
    .inline_label(true);
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<Contact>().resolve_using(|_| async { Ok(Contact("Leeds")) }))
            .schema(schema),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.0.props.value", "Bath")
        .equals("page.schema.0.schema.1.schema.0.props.inlineLabel", true)
        .equals(
            "page.schema.0.schema.1.schema.0.expressions.value",
            json!({"entryValue": [{"state": "address.city"}, {"value": null}]}),
        )
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.props.value",
            "York",
        )
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.props.inlineLabel",
            true,
        )
        .missing("page.schema.0.schema.1.schema.1.schema.0.expressions")
        .equals(
            "page.schema.0.schema.1.schema.2.schema.0.props.value",
            Value::Null,
        )
        .missing("page.schema.0.schema.1.schema.2.schema.0.expressions")
        .equals(
            "page.schema.0.schema.1.schema.2.schema.1.props.value",
            "Leeds",
        )
        .equals("page.schema.0.schema.2.props.value", "London");
}

#[laravel::test]
async fn state_entries_inherit_prefixes_inside_each_item_and_use_the_slots_own_container() {
    let contact = Section::new("Contact")
        .state_path("profile")
        .header([
            Component::from(TextInput::new("address.city").default("London")),
            TextEntry::new("city").into(),
        ])
        .schema(
            Schema::new([
                Component::from(TextInput::new("address.office.city")),
                TextEntry::new("city")
                    .default("Unknown")
                    .tooltip(|context: Context| async move {
                        let city = TextEntry::new("city").resolve_value(&context).await?;
                        assert_eq!(&city, context.entry_value());
                        Ok(city.as_str().expect("city").to_owned())
                    })
                    .into(),
            ])
            .data_path("office"),
        );
    let schema = Schema::new([Repeater::new("contacts").schema([contact])])
        .from_state(true)
        .data_path("address");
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
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.schema.1.props.value",
            "London",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.schema.1.expressions.value",
            json!({"entryValue": [
                {"state": "contacts.lead.profile.header.address.city"}, {"value": null}
            ]}),
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.2.props.tooltip",
            "Bath",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.2.expressions.value",
            json!({"entryValue": [
                {"state": "contacts.lead.profile.address.office.city"}, {"value": "Unknown"}
            ]}),
        );
}

#[laravel::test]
async fn state_entries_treat_withheld_undeclared_and_non_scalar_fields_as_absent() {
    let schema = Schema::new([
        Component::from(TextInput::new("secret").hidden(true).default("Private")),
        Repeater::new("members")
            .schema([TextInput::new("name")])
            .into(),
        TextEntry::new("secret")
            .default(u64::MAX)
            .tooltip(|context: Context| async move {
                Ok(context.entry_value().as_u64().expect("integer").to_string())
            })
            .into(),
        TextEntry::new("members").default(false).into(),
        TextEntry::new("missing").default("\u{2003}").into(),
    ])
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
        .equals("page.schema.0.schema.2.props.value", u64::MAX.to_string())
        .equals("page.schema.0.schema.2.props.tooltip", u64::MAX.to_string())
        .equals(
            "page.schema.0.schema.2.expressions.value",
            json!({"entryValue": [{"state": "secret"}, {"value": u64::MAX.to_string()}]}),
        )
        .equals("page.schema.0.schema.3.props.value", false)
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.value", Value::Null)
        .missing("page.schema.0.schema.4.expressions");
}

#[laravel::test]
async fn expressions_read_rendered_item_selectors_but_direct_previews_only_read_fields() {
    let schema = Schema::new([
        Component::from(Repeater::new("notes").record_identity(true).schema([
            TextEntry::new("_record").default("Missing"),
            TextEntry::new("status").value(when(state("_record").is(7), "Existing", "New")),
            TextEntry::new("private").value(state("private").is_filled()),
        ])),
        Repeater::new("private")
            .record_identity(true)
            .hidden(true)
            .into(),
        TextEntry::new("withheld")
            .value(state("private.0._record").is_filled())
            .into(),
        TextEntry::new("container")
            .value(state("notes.lead").is_filled())
            .into(),
        Repeater::new("private").key("plain").into(),
        TextInput::new("trigger").live(true).into(),
    ])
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
            "page.schema.0.schema.0.schema.0.schema.0.props.value",
            "Missing",
        )
        .missing("page.schema.0.schema.0.schema.0.schema.0.expressions")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.props.value",
            "Existing",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.expressions.value.entryValue.0.if.0.eq.0.state",
            "notes.lead._record",
        )
        .equals("page.schema.0.schema.0.schema.0.schema.2.props.value", false)
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.props.value",
            "New",
        )
        .equals("page.schema.0.schema.2.props.value", false)
        .equals("page.schema.0.schema.3.props.value", false);

    values["trigger"] = json!("edit");
    let response = app
        .post(METHODS)
        .json(common::update("trigger", &values))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
    assert_eq!(response["schema"][2]["props"]["value"], false);
}

#[laravel::test]
async fn previews_do_not_read_raw_state_during_schema_or_visibility_resolution() {
    let details = |context: Context| async move {
        let city = TextEntry::new("city").resolve_value(&context).await?;
        Ok(Schema::new([Text::new(
            city.as_str().unwrap_or("Pending").to_owned(),
        )]))
    };
    let schema = Schema::new([
        Component::from(Section::new("Before").schema(details)),
        TextInput::new("city").into(),
        TextInput::new("secret").hidden(true).into(),
        Section::new("After").schema(details).into(),
        TextInput::new("district")
            .visible(|context: Context| async move {
                Ok(!TextEntry::new("secret")
                    .resolve_value(&context)
                    .await?
                    .is_null())
            })
            .into(),
        TextEntry::new("city").into(),
    ])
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
        .equals("page.schema.0.schema.5.props.value", "Bath");
}

#[laravel::test]
async fn state_entries_send_expression_defaults_but_keep_callback_defaults_lazy_and_server_only() {
    let schema = Schema::new([
        Component::from(TextInput::new("city").default("Bath")),
        TextInput::new("region").default("\u{2003}").into(),
        TextEntry::new("city")
            .value(Value::Null)
            .default("Original")
            .into(),
        TextEntry::new("city")
            .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) })
            .into(),
        TextEntry::new("region")
            .default(when(state("city").is("Bath"), "West", "Other"))
            .into(),
        TextEntry::new("region")
            .default(|_| async { Ok(json!("South")) })
            .into(),
        TextEntry::new("region")
            .value(when(state("city").is("Bath"), "West", ""))
            .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) })
            .into(),
    ])
    .from_state(true);
    let app = common::form_app(Form::new("settings").schema(schema));

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.2.props.value", "Original")
        .missing("page.schema.0.schema.2.expressions")
        .equals("page.schema.0.schema.3.props.value", "Bath")
        .missing("page.schema.0.schema.3.expressions")
        .equals("page.schema.0.schema.4.props.value", "West")
        .equals(
            "page.schema.0.schema.4.expressions.value",
            json!({"entryValue": [{"state": "region"}, {"if": [
                {"eq": [{"state": "city"}, {"value": "Bath"}]}, {"value": "West"}, {"value": "Other"}
            ]}]}),
        )
        .equals("page.schema.0.schema.5.props.value", "South")
        .missing("page.schema.0.schema.5.expressions")
        .equals("page.schema.0.schema.6.props.value", "West")
        .missing("page.schema.0.schema.6.expressions");
}

#[laravel::test]
async fn dynamic_item_schemas_select_their_own_relative_data_without_changing_the_form() {
    let contacts = Repeater::new("contacts").schema(|context: Context| async move {
        let index = context.item_index().expect("index");
        Ok(
            Schema::new([Section::new("Contact").schema([TextEntry::new("name")])])
                .data_path(format!("contacts.{index}")),
        )
    });
    let schema = Schema::new([Component::from(contacts), TextEntry::new("name").into()])
        .data(json!({"company": {"name": "Acme", "contacts": [{"name": "Ada"}, {"name": "Bea"}]}}))
        .data_path("company");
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
            Ok(Schema::new([TextInput::new("name")]).data_path(format!("members.{index}")))
        });
    let schema =
        Schema::new([members]).data(json!({"allowed": true, "members": [{"allowed": false}]}));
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
            Schema::new([name]).data_path(if context.get("mode") == "work" {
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
    .data(json!({"company": {"name": "Acme"}, "personal": {"name": "Ada"}}))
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
async fn missing_paths_never_fall_back_to_the_owner_and_hidden_entries_skip_their_value() {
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
            .value(|_| async { Err(laravel::Error::msg("hidden value evaluated")) }),
    ])
    .data(json!({"name": "Root", "contact": null}))
    .data_path("contact.address");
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
    .data(json!({"list": ["first", "second"], "map": {"01": "padded", "+1": "signed"}}));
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
    let schema = Schema::new([
        TextEntry::new("name").default(|_| async { Ok(json!(" Ada ")) }),
        TextEntry::new("name").value("\t").default("\u{a0}"),
        TextEntry::new("name").value(" Bea ").default("Other"),
    ])
    .data(json!({"name": "\u{2003}"}));
    let app = common::form_app(Form::new("settings").schema(schema));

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
        assert!(catch_unwind(|| Schema::default().data_path(path)).is_err());
    }
    assert!(catch_unwind(|| TextEntry::new("account.___")).is_err());
}

#[laravel::test]
async fn entries_reject_containers_and_custom_props_that_replace_the_displayed_value() {
    for schema in [
        Schema::new([TextEntry::new("customer")]).data(json!({"customer": {"secret": "private"}})),
        Schema::new([TextEntry::new("customer").default(json!(["private"]))]),
        Schema::new([TextEntry::new("customer").value(when(
            state("show").is_true(),
            json!({"secret": "private"}),
            json!("Guest"),
        ))]),
        Schema::new([TextEntry::new("customer")
            .value(state("show").is_true())
            .default(switch(
                state("mode"),
                json!("Guest"),
                [case("all", json!(["private"]))],
            ))]),
        Schema::new([Entry::custom(
            "customer",
            CustomComponent::new("card", json!({"value": 1})),
        )]),
    ] {
        let app = common::form_app(Form::new("settings").schema(schema));
        app.get(PAGE).await.assert_server_error();
    }
}
