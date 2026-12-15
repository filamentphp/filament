//! The shared conformance cases in `conformance/cases/`, which Laravel PHP and Laravel Go run too,
//! against the fixture panel that `conformance/README.md` describes.

#[path = "conformance/actions.rs"]
mod actions;
mod common;
#[path = "conformance/entries.rs"]
mod entries;
#[path = "conformance/fill_callbacks.rs"]
mod fill_callbacks;
#[path = "conformance/persistence.rs"]
mod persistence;
#[path = "conformance/section_slots.rs"]
mod section_slots;
#[path = "conformance/select_defaults.rs"]
mod select_defaults;
#[path = "conformance/subjects.rs"]
mod subjects;

use std::fmt::Write as _;
use std::fs;
use std::future;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::expression::{all, any, case, state, switch, value, when};
use filament::forms::{
    BoxFuture, Field, FieldBase, FileUpload, FileUploadPanelLayout, Form, InputType, Repeater,
    ResolvedField, Select, SelectOption, TextInput,
};
use filament::infolists::TextEntry;
use filament::navigation::NavigationGroup;
use filament::props::{Prop, Props};
use filament::schemas::{
    Breakpoint, Component, CustomComponent, HeadingLevel, Section, Span, Text, UnorderedList,
};
use filament::{
    Alignment, Color, Context, FontWeight, Heroicon, IconSize, Page, Panel, Schema, TextSize,
    Upload,
};
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::validation::{Field as RuleField, InvalidInput, Rule, RuleError, ValidationRule};
use serde::de::IgnoredAny;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

/// The fixture panel, also built by `laravel-php/filament/tests/ConformanceTest.php` and
/// `laravel-go/filament/conformance_test.go`. Its form fills
/// with the values of its last submission.
#[expect(
    clippy::too_many_lines,
    reason = "one fixture composes the shared conformance schemas without changing their behavior"
)]
fn fixture() -> Panel {
    let submitted = Arc::new(Mutex::new(json!({})));
    let filled = Arc::clone(&submitted);
    let form = Form::new("form")
        .fill_using(move |_| {
            let values = filled.lock().expect("lock").clone();
            async move { Ok(values) }
        })
        .schema([
            Component::from(
                Section::new("Profile")
                    .description("Who you are")
                    .schema(|_| async {
                        Err::<Vec<Component>, _>(laravel::Error::msg(
                            "the replaced schema callback ran",
                        ))
                    })
                    .schema([
                        Component::from(
                            TextInput::new("name")
                                .required(true)
                                .max_length(10)
                                .placeholder("Your name"),
                        ),
                        TextInput::new("email").email().into(),
                    ]),
            ),
            Select::new("country")
                .required(true)
                .options([
                    SelectOption::new("fr", "France"),
                    SelectOption::new("us", "United States"),
                    SelectOption::new("de", "Germany").disabled(true),
                ])
                .into(),
            Select::new("tags")
                .multiple(true)
                .options([("a", "A"), ("b", "B")])
                .into(),
            Select::new("owner")
                .get_search_results_using(|context: Context, search: String| async move {
                    let country = context
                        .state()
                        .get_string("country")
                        .unwrap_or_else(|| "-".to_owned());

                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} in {country}"),
                    )])
                })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                })
                .into(),
            Select::new("reviewers")
                .multiple(true)
                .get_search_results_using(|_, _: String| async { Ok(Vec::new()) })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                })
                .into(),
            Select::new("secret")
                .hidden(true)
                .get_search_results_using(|_, _: String| async {
                    Ok(vec![SelectOption::new("1", "One")])
                })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), value))
                        .collect())
                })
                .into(),
            TextInput::new("city")
                .live(true)
                .after_state_updated(|context: Context| async move {
                    let city = context.state().get_string("city").unwrap_or_default();
                    context.state().set("summary", format!("Lives in {city}"));

                    Ok(())
                })
                .into(),
            TextInput::new("summary").into(),
            Repeater::new("members")
                .schema([Component::from(TextInput::new("name").required(true))])
                .into(),
            Section::new("Locked")
                .key("locked")
                .disabled(true)
                .schema([Component::from(
                    Repeater::new("archived").schema([Component::from(TextInput::new("name"))]),
                )])
                .into(),
        ])
        .submit_using(move |_, values: Value| {
            *submitted.lock().expect("lock") = values;
            async { Ok(()) }
        });

    let edges = edges();

    let expressions = expressions();

    let documents = Upload::new("documents")
        .max_size(1)
        .accepted_file_types(["image/png"])
        .scope_using(|_| async { Ok(Some("member".to_owned())) })
        .preview_url_using(|_, _| async { Ok(Some(String::new())) })
        .get_downloadable_file_url_using(|_, _| async { Ok(Some(" \u{a0}\u{feff}".to_owned())) });
    let receipts = Upload::new("receipts")
        .max_size(1)
        .accepted_file_types(["image/png"])
        .rate_limit(1)
        .metadata_rate_limit(2)
        .scope_using(|_| async { Ok(Some("member".to_owned())) });
    let restricted = Upload::new("restricted")
        .max_size(1)
        .accepted_file_types(["image/png"])
        .scope_using(|_| async { Ok(None) });

    Panel::new("admin").pages([
        Page::new("conformance")
            .title("Conformance")
            .content(Schema::new(
                [
                    Component::from(Text::new("Fill in the form.")),
                    form.into(),
                    edges.into(),
                    expressions.into(),
                ]
                .into_iter()
                .chain(area_forms()),
            )),
        combinations(),
        schema_layout(),
        dynamic_items(),
        section_slots::page(),
        actions::page(),
        entries::page(),
        entries::text(),
        entries::repeatable(),
        subjects::page(),
        Page::new("numbers").title("Numbers").content([numbers()]),
        persistence::page(),
        record_items(),
        Page::new("text-colors").content([text_colors()]),
        Page::new("custom-colors").content([custom_colors()]),
        selects(),
        select_groups(),
        select_siblings(),
        select_counts(),
        option_predicates(),
        text_inputs(),
        field_bases(),
        Page::new("upload-access").content([
            Form::new("files").schema([
                Component::from(FileUpload::new("documents").upload(documents.clone())),
                FileUpload::new("receipts").upload(receipts).into(),
                FileUpload::new("restricted").upload(restricted).into(),
                FileUpload::new("hidden").upload(documents.clone()).hidden(true).into(),
                FileUpload::new("disabled").upload(documents.clone()).disabled(true).into(),
                TextInput::new("ordinary").into(),
                FileUpload::new("sibling").upload(documents.clone()).into(),
                FileUpload::new("photo").key("archive.photo").upload(documents.clone()).into(),
                Repeater::new("rows").key("archive.rows").into(),
            ]),
            Form::new("files.archive").schema([FileUpload::new("documents").upload(documents.clone())]),
        ]),
        Page::new("file-upload").content([Form::new("files")
            .schema([
                FileUpload::new("cover").upload(documents.clone()).required(true),
                FileUpload::new("photos")
                    .upload(documents)
                    .multiple(true)
                    .with_file_names(true)
                    .reorderable(true)
                    .panel_layout(FileUploadPanelLayout::Grid)
                    .max_files(2)
                    .max_parallel_uploads(1)
                    .image_editor(true)
                    .image_aspect_ratio("1:1"),
            ])
            .submit_using(|_, _: Value| async { Ok(()) })]),
        repeater_operations(),
        repeater_simple(),
        sections(),
        section_collapse(),
        unordered_list(),
        Page::new("repeater-simple-invalid").content([Form::new("form").schema([Section::new(
            "Dynamic",
        )
        .schema(|_| async {
            Ok(vec![Component::from(
                Repeater::new("items")
                    .simple(TextInput::new("value"))
                    .record_identity(true),
            )])
        })])]),
        fill_callbacks::page(),
        fill_callbacks::error_page(),
        expression_basics(),
        Page::new("lock-resolution").content([lock_resolution()]),
        Page::new("validation").content([validation()]),
        Page::new("validation-shortcuts").content([validation_shortcuts()]),
        expression_reads(),
        regressions_page(),
        select_defaults::page(),
        Page::new("protected-defaults").content([
            Component::from(recording(
                "form",
                vec![
                    Repeater::new("items")
                        .schema([
                            Component::from(
                                TextInput::new("kind")
                                    .disabled(true)
                                    .default("K")
                                    .submitted_when_disabled(true),
                            ),
                            TextInput::new("code")
                                .disabled(true)
                                .default(|context: Context| async move {
                                    Ok(format!(
                                        "from-{}",
                                        context.get_string("kind").unwrap_or_default()
                                    ))
                                })
                                .submitted_when_disabled(true)
                                .into(),
                        ])
                        .into(),
                    TextInput::new("plan")
                        .disabled(true)
                        .default("free")
                        .submitted_when_disabled(true)
                        .into(),
                    TextInput::new("limit")
                        .disabled(true)
                        .default(|context: Context| async move {
                            Ok(format!(
                                "limit-{}",
                                context.get_string("plan").unwrap_or_default()
                            ))
                        })
                        .submitted_when_disabled(true)
                        .into(),
                ],
            )),
            Form::new("hooks")
                .schema([
                    Component::from(TextInput::new("category").after_state_updated(
                        |context: Context| async move {
                            context.set("category", "hooked");
                            Ok(())
                        },
                    )),
                    Repeater::new("items")
                        .schema([TextInput::new("code").disabled(true).default(
                            |context: Context| async move {
                                Ok(format!(
                                    "from-{}",
                                    context.get_string("/category").unwrap_or_default()
                                ))
                            },
                        )])
                        .into(),
                ])
                .into(),
            Component::from(recording(
                "editable",
                vec![
                    TextInput::new("plan").disabled(true).default("free").into(),
                    TextInput::new("tier").hidden(true).default("gold").into(),
                    TextInput::new("summary")
                        .default(|context: Context| async move {
                            Ok(format!(
                                "summary-{}",
                                context.get_string("plan").unwrap_or_default()
                            ))
                        })
                        .into(),
                    TextInput::new("badge")
                        .default(|context: Context| async move {
                            Ok(format!(
                                "badge-{}",
                                context.get_string("tier").unwrap_or_default()
                            ))
                        })
                        .into(),
                ],
            )),
            Component::from(settled_defaults("settled-sibling", true, false)),
            Component::from(settled_defaults("settled-alone", false, false)),
            Component::from(settled_defaults("settled-helper", false, true)),
            Component::from(
                recording(
                    "settled-label",
                    vec![
                        TextInput::new("plan")
                            .hidden(true)
                            .submitted_when_hidden(true)
                            .into(),
                        Repeater::new("items")
                            .schema([
                                Component::from(TextInput::new("label").default(
                                    |context: Context| async move {
                                        Ok(format!(
                                            "label-{}",
                                            context.get_string("../../plan").unwrap_or_default()
                                        ))
                                    },
                                )),
                                TextInput::new("code")
                                    .disabled(true)
                                    .submitted_when_disabled(true)
                                    .default(|context: Context| async move {
                                        Ok(format!(
                                            "code-{}",
                                            context.get_string("label").unwrap_or_default()
                                        ))
                                    })
                                    .into(),
                            ])
                            .into(),
                        TextInput::new("trigger")
                            .after_state_updated(|context: Context| async move {
                                let seen = context.get_string("items.n1.code").unwrap_or_default();
                                context.set("seen", seen);
                                Ok(())
                            })
                            .into(),
                        TextInput::new("seen").into(),
                    ],
                )
                .fill_using(|_| async { Ok(json!({ "plan": "real" })) }),
            ),
            Component::from(
                recording(
                    "new-defaults",
                    vec![
                        TextInput::new("source")
                            .disabled(|context: Context| async move {
                                Ok(context.get("phase") == "review")
                            })
                            .submitted_when_disabled(true)
                            .into(),
                        TextInput::new("secondary_source")
                            .disabled(
                                |context: Context| async move { Ok(context.get("choice") == "b") },
                            )
                            .submitted_when_disabled(true)
                            .into(),
                        TextInput::new("phase")
                            .submitted(false)
                            .after_state_updated(|context: Context| async move {
                                if context.get("phase") == "clear" {
                                    context.set("choice", Value::Null);
                                } else if context.get("phase") == "assign" {
                                    context.set("choice", "a");
                                    context.set("pick", 7);
                                }

                                context.set("phase", "review");
                                Ok(())
                            })
                            .into(),
                        Section::new("Details")
                            .schema(|context: Context| async move {
                                if context.get("phase") != "review" {
                                    return Ok(Vec::new());
                                }

                                Ok(vec![
                                    TextInput::new("secondary_choice")
                                        .default(|context: Context| async move {
                                            Ok(context
                                                .get_string("secondary_source")
                                                .unwrap_or_default())
                                        })
                                        .into(),
                                    Section::new("Choice")
                                        .schema(|context: Context| async move {
                                            if context.get("secondary_choice").is_null() {
                                                return Ok(Vec::new());
                                            }
                                            Ok(vec![
                                                TextInput::new("choice")
                                                    .default(|context: Context| async move {
                                                        Ok(context
                                                            .get_string("source")
                                                            .unwrap_or_default())
                                                    })
                                                    .into(),
                                            ])
                                        })
                                        .into(),
                                    Select::new("pick")
                                        .multiple(|context: Context| async move {
                                            Ok(context.get("secondary_choice") == "c")
                                        })
                                        .options([("7", "Seven")])
                                        .into(),
                                ])
                            })
                            .into(),
                    ],
                )
                .fill_using(|_| async {
                    Ok(json!({ "source": "b", "secondary_source": "d", "phase": "draft" }))
                }),
            ),
            Component::from(
                recording(
                    "converted-defaults",
                    vec![
                        TextInput::new("mode").into(),
                        TextInput::new("source")
                            .disabled(|context: Context| async move { Ok(context.get("mode") == "7") })
                            .submitted_when_disabled(true)
                            .into(),
                        TextInput::new("phase")
                            .submitted(false)
                            .after_state_updated(|context: Context| async move {
                                if context.get("phase") == "assign" || context.get("phase") == "invalid" {
                                    context.set("pick", 7);
                                    context.set("cleared", Value::Null);
                                    context.set("switching", json!([7, 8]));
                                    context.set("rows", json!([{ "name": "written", "clear": null }]));
                                }
                                if context.get("phase") == "invalid" {
                                    context.set("confirmation", Value::Null);
                                }
                                context.set("mode", 7);
                                context.set("phase", "review");
                                Ok(())
                            })
                            .into(),
                        Section::new("Details")
                            .schema(|context: Context| async move {
                                if context.get("phase") != "review" {
                                    return Ok(Vec::new());
                                }
                                Ok(vec![
                                    TextInput::new("choice")
                                        .default(|context: Context| async move {
                                            Ok(context.get_string("source").unwrap_or_default())
                                        })
                                        .into(),
                                    Select::new("switching")
                                        .multiple(|context: Context| async move { Ok(context.get("choice") == "b") })
                                        .options([("7", "Seven"), ("8", "Eight")])
                                        .into(),
                                    Section::new("Converted")
                                        .schema(|context: Context| async move {
                                            if context.get("mode") != "7" {
                                                return Ok(Vec::new());
                                            }
                                            Ok(vec![
                                                TextInput::new("after_conversion")
                                                    .required(true)
                                                    .default(|context: Context| async move {
                                                        Ok(context.get_string("source").unwrap_or_default())
                                                    })
                                                    .into(),
                                                Select::new("pick").options([("7", "Seven")]).default("7").into(),
                                                EmptyList::new("cleared").into(),
                                                TextInput::new("confirmation")
                                                    .required(true)
                                                    .default("confirmed")
                                                    .into(),
                                                Repeater::new("rows")
                                                    .schema([
                                                        TextInput::new("name").default("fallback").fill_using(
                                                            |_: Context, value: Value| async move {
                                                                Ok(Value::String(format!(
                                                                    "filled:{}",
                                                                    value.as_str().unwrap_or_default()
                                                                )))
                                                            },
                                                        ),
                                                        TextInput::new("clear").default("fallback"),
                                                        TextInput::new("derived").default(
                                                            |context: Context| async move {
                                                                Ok(context
                                                                    .get_string("../../source")
                                                                    .unwrap_or_default())
                                                            },
                                                        ),
                                                    ])
                                                    .into(),
                                            ])
                                        })
                                        .into(),
                                ])
                            })
                            .into(),
                    ],
                )
                .fill_using(|_| async { Ok(json!({ "mode": "draft", "source": "b", "phase": "draft" })) }),
            ),
            Component::from(
                recording(
                    "protected-numbers",
                    vec![
                        TextInput::new("mode").submitted(false).into(),
                        TextInput::new("phase")
                            .submitted(false)
                            .after_state_updated(|context: Context| async move {
                                context.set("mode", "review");

                                Ok(())
                            })
                            .into(),
                        TextInput::new("source")
                            .input_type(|context: Context| async move {
                                Ok(if context.get("mode") == "review"
                                    && context.get("trigger") == json!(7)
                                {
                                    InputType::Integer
                                } else {
                                    InputType::Text
                                })
                            })
                            .disabled(|context: Context| async move {
                                Ok(context.get("mode") == "review")
                            })
                            .submitted_when_disabled(true)
                            .fill_using(|_: Context, value: Value| async move {
                                let number = value
                                    .as_str()
                                    .and_then(|text| text.parse::<i64>().ok())
                                    .or_else(|| value.as_i64())
                                    .unwrap_or_default();

                                Ok(Value::from(number + 1))
                            })
                            .into(),
                        Select::new("choices")
                            .options([("7", "Seven"), ("8", "Eight")])
                            .multiple(|context: Context| async move {
                                Ok(context.get("mode") != "review"
                                    || context.get("trigger") == json!(7))
                            })
                            .disabled(|context: Context| async move {
                                Ok(context.get("mode") == "review")
                            })
                            .submitted_when_disabled(true)
                            .into(),
                        TextInput::new("trigger")
                            .input_type(|context: Context| async move {
                                Ok(if context.get("mode") == "review" {
                                    InputType::Integer
                                } else {
                                    InputType::Text
                                })
                            })
                            .disabled(|context: Context| async move {
                                Ok(context.get("mode") == "review")
                            })
                            .submitted(false)
                            .into(),
                        TextInput::new("reverse")
                            .input_type(|context: Context| async move {
                                Ok(if context.get("mode") == "review" {
                                    InputType::Text
                                } else {
                                    InputType::Integer
                                })
                            })
                            .hidden(|context: Context| async move {
                                Ok(context.get("mode") == "review")
                            })
                            .submitted_when_hidden(true)
                            .into(),
                        Repeater::new("rows")
                            .disabled(|context: Context| async move {
                                Ok(context.get("mode") == "review")
                            })
                            .submitted_when_disabled(true)
                            .schema([TextInput::new("quantity").input_type(
                                |context: Context| async move {
                                    Ok(if context.get("../../mode") == "review" {
                                        InputType::Integer
                                    } else {
                                        InputType::Text
                                    })
                                },
                            )])
                            .into(),
                        Section::new("Details")
                            .schema(|context: Context| async move {
                                if context.get("mode") != "review" {
                                    return Ok(Vec::new());
                                }

                                Ok(vec![
                                    TextInput::new("derived")
                                        .default(|context: Context| async move {
                                            Ok(if context.get("source") == json!(7)
                                                && context.get("reverse") == "23"
                                                && context.get("rows.0.quantity") == json!(11)
                                            {
                                                "converted"
                                            } else {
                                                "stale"
                                            }
                                            .to_owned())
                                        })
                                        .into(),
                                    TextInput::new("protected_derived")
                                        .disabled(true)
                                        .submitted_when_disabled(true)
                                        .default(|context: Context| async move {
                                            Ok(if context.get("source") == json!(7) {
                                                "converted"
                                            } else {
                                                "stale"
                                            }
                                            .to_owned())
                                        })
                                        .into(),
                                    TextInput::new("confirmation").required(true).into(),
                                ])
                            })
                            .into(),
                    ],
                )
                .fill_using(|_| async {
                    Ok(json!({
                        "mode": "draft",
                        "source": "6",
                        "choices": [7, 8],
                        "trigger": "7",
                        "reverse": 23,
                        "rows": [{ "quantity": "11" }],
                    }))
                }),
            ),
        ]),
    ])
}

fn schema_layout() -> Page {
    Page::new("schema-layout").content(
        Schema::new([
            Component::from(Section::new("Empty").key("empty").columns(4)),
            Section::new("Hidden")
                .key("hidden")
                .column_span_full()
                .hidden(true)
                .schema(Schema::new([Text::new("Never sent")]).columns(4))
                .into(),
            Form::new("layout")
                .column_span_full()
                .fill_using(|_| async { Ok(json!({ "contacts": { "i1": {} } })) })
                .columns([(Breakpoint::Md, 2)])
                .gap(false)
                .schema([
                    Component::from(
                        TextInput::new("mode")
                            .default("wide")
                            .live(true)
                            .partially_render_components_after_state_updated(["details"]),
                    ),
                    Section::new("Details")
                        .key("details")
                        .column_span([
                            (Breakpoint::Md, Span::Count(2)),
                            (Breakpoint::Xl, Span::Full),
                        ])
                        .schema(|context: Context| async move {
                            let schema = Schema::new([
                                TextInput::new("first").default("Ada").column_span(2),
                                TextInput::new("last").default("Lovelace"),
                            ]);

                            Ok(if context.get_string("mode").as_deref() == Some("wide") {
                                schema.columns(3).dense(true)
                            } else {
                                schema
                            })
                        })
                        .into(),
                    Repeater::new("contacts")
                        .columns(2)
                        .schema([
                            TextInput::new("city").default("York"),
                            TextInput::new("country").default("GB"),
                        ])
                        .into(),
                ])
                .into(),
            Form::new("other")
                .schema([TextInput::new("first").default("Separate")])
                .into(),
        ])
        .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
        .dense(true),
    )
}

/// Multiple selects whose chosen values count within fixed, callback and expression limits, a
/// single select that ignores them, and a select that searches the server past its own cap.
fn select_counts() -> Page {
    let options = || {
        [
            SelectOption::new("a", "A"),
            SelectOption::new("b", "B"),
            SelectOption::new("c", "C"),
            SelectOption::new("d", "D"),
            SelectOption::new("x", "X").disabled(true),
        ]
    };
    let strict = || state("mode").is("strict");

    Page::new("select-counts").content([accepting(
        "counts",
        vec![
            Component::from(TextInput::new("mode")),
            Select::new("tags")
                .multiple(true)
                .options(options())
                .min_items(1)
                .max_items(3)
                .into(),
            Select::new("worded")
                .multiple(true)
                .searchable(true)
                .options(options())
                .min_items(2)
                .max_items(2)
                .max_items_message("Only :count fit.")
                .validation_messages([
                    ("min", "Pick at least :min."),
                    ("max", "Pick at most :max."),
                ])
                .into(),
            Select::new("following")
                .multiple(true)
                .options(options())
                .min_items(|context: Context| async move {
                    Ok((context.get_string("mode").as_deref() == Some("strict")).then_some(1))
                })
                .max_items(when(strict(), Some(1), Some(3)))
                .max_items_message(when(strict(), "Strict mode allows one.", ""))
                .into(),
            Select::new("single").options(options()).min_items(2).into(),
            Select::new("remote")
                .multiple(true)
                .max_items(200)
                .validation_messages([("max", "Remote allows :max.")])
                .get_search_results_using(|_, _: String| async { Ok(Vec::new()) })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), value))
                        .collect())
                })
                .into(),
        ],
    )])
}

/// Selects whose options sit in groups, from fixed options, a search and a label callback.
fn select_siblings() -> Page {
    let options = || [("1", "One"), ("2", "Two"), ("3", "Three")];

    Page::new("select-siblings").content([Form::new("siblings").schema([
        Component::from(
            Repeater::new("members").schema([
                Component::from(
                    Select::new("role")
                        .options(options())
                        .fix_indistinct_state(true),
                ),
                Select::new("topics")
                    .multiple(true)
                    .options(options())
                    .fix_indistinct_state(true)
                    .into(),
            ]),
        ),
        Repeater::new("teams")
            .schema([
                Component::from(
                    Select::new("lead")
                        .multiple(true)
                        .options(options())
                        .disable_options_when_selected_in_sibling_repeater_items(),
                ),
                Select::new("team")
                    .options(options())
                    .fix_indistinct_state(|_: Context| async { Ok(false) })
                    .into(),
            ])
            .into(),
    ])])
}

fn select_groups() -> Page {
    Page::new("select-groups").content([accepting(
        "groups",
        vec![
            Component::from(
                Select::new("nested")
                    .options([
                        SelectOption::new("top", "Top"),
                        SelectOption::group(
                            "In process",
                            [("draft", "Draft"), ("review", "Review")],
                        ),
                    ])
                    .disable_option_when(
                        |_, value: String, _| async move { Ok(value == "review") },
                    ),
            ),
            Select::new("grouped")
                .multiple(true)
                .options([SelectOption::group(
                    "Reviewed",
                    [
                        SelectOption::new("published", "Published"),
                        SelectOption::new("rejected", "Rejected").disabled(true),
                    ],
                )])
                .into(),
            Select::new("remote")
                .get_search_results_using(|_, search: String| async move {
                    Ok(vec![SelectOption::group(
                        "People",
                        [("1", format!("Ada {search}"))],
                    )])
                })
                .get_option_labels_using(|_, _| async {
                    Ok(vec![SelectOption::group("People", [("1", "Ada")])])
                })
                .into(),
        ],
    )])
}

/// Selects with fixed messages, callback messages, and expression messages.
fn selects() -> Page {
    let portuguese = || state("mode").is("pt");

    let tuning = accepting(
        "tuning",
        vec![
            Select::new("initial")
                .options_limit(when(state("limited").is("b"), 5_u32, 2_u32))
                .search_debounce(|context: Context| async move {
                    context.set("limited", "debounce");
                    Ok(Duration::from_millis(500))
                })
                .options(|context: Context| async move {
                    context.set("limited", "options");
                    Ok(vec![
                        SelectOption::new("1", "Ada"),
                        SelectOption::new("2", "Grace"),
                    ])
                })
                .selectable_placeholder(|context: Context| async move {
                    Ok(context.get_string("limited").as_deref() == Some("b"))
                })
                .get_search_results_using(|_, search: String| async move {
                    Ok(vec![SelectOption::new("3", format!("Match {search}"))])
                })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                })
                .into(),
            Select::new("limited")
                .searchable(true)
                .options_limit(1)
                .search_values(state("initial").is("7"))
                .options([("a", "Alpha"), ("b", "Beta")])
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "initial": "7", "limited": "b" })) });

    Page::new("selects").content([
        Component::from(accepting(
            "messages",
            vec![
                Component::from(TextInput::new("mode")),
                Select::new("plain").options([("a", "A")]).into(),
                Select::new("worded")
                    .selectable_placeholder(false)
                    .no_options_message("No statuses yet.")
                    .no_search_results_message("No matching statuses.")
                    .search_prompt("Type a status.")
                    .searching_message("Looking for statuses…")
                    .into(),
                Select::new("computed")
                    .selectable_placeholder(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() != Some("pt"))
                    })
                    .no_options_message(|context: Context| async move {
                        Ok(if context.get_string("mode").as_deref() == Some("pt") {
                            "Sem opções."
                        } else {
                            "No options."
                        }
                        .to_owned())
                    })
                    .into(),
                Select::new("following")
                    .selectable_placeholder(portuguese())
                    .no_search_results_message(when(portuguese(), "Nenhuma opção.", ""))
                    .into(),
            ],
        )),
        Component::from(tuning),
    ])
}

fn option_predicates() -> Page {
    let options = || {
        vec![
            SelectOption::new("a", "Alpha"),
            SelectOption::new("b", "Beta"),
            SelectOption::new("x", "Explicit").disabled(true),
        ]
    };
    let disable = |context: Context, value: String, label: String| async move {
        if value == "x"
            || value == "extra"
            || context.get_string("mode").as_deref() == Some("predicate-error")
        {
            return Err(laravel::Error::msg("predicate failed"));
        }
        let disabled = context.get_string("mode").as_deref() == Some("block")
            && value == "b"
            && label == "Beta";
        context.set("mode", "mutated");
        Ok(disabled)
    };
    let source = move |context: Context| async move {
        context.set("mode", "mutated");
        Ok(options())
    };
    let remote = move |name: &str| {
        Select::new(name)
            .get_search_results_using(move |context: Context, _: String| source(context))
            .get_option_labels_using(move |context: Context, _: Vec<String>| async move {
                let mode = context.get_string("mode");
                context.set("mode", "mutated");
                Ok(match mode.as_deref() {
                    Some("error") => return Err(laravel::Error::msg("resolver failed")),
                    Some("conflict-label") => vec![
                        SelectOption::new("a", "Alpha"),
                        SelectOption::new("a", "Changed"),
                    ],
                    Some("conflict") => vec![
                        SelectOption::new("a", "Alpha"),
                        SelectOption::new("a", "Alpha").disabled(true),
                    ],
                    Some("explicit") => vec![SelectOption::new("b", "Beta").disabled(true)],
                    Some("identities") => vec![
                        SelectOption::new("0", "Zero"),
                        SelectOption::new("00", "Leading zero"),
                        SelectOption::new("1", "One"),
                        SelectOption::new("01", "Leading one"),
                    ],
                    Some("aliases") => vec![
                        SelectOption::new("0", "Zero"),
                        SelectOption::new("1", "One"),
                    ],
                    _ => vec![
                        SelectOption::new("x", "Explicit").disabled(true),
                        SelectOption::new("b", "Beta"),
                        SelectOption::new("a", "Alpha"),
                        SelectOption::new("a", "Alpha"),
                        SelectOption::new("extra", "Unrequested"),
                    ],
                })
            })
            .disable_option_when(disable)
    };

    Page::new("option-predicates").content([recording(
        "choices",
        vec![
            Component::from(TextInput::new("mode").live(true)),
            Select::new("fixed")
                .options(options())
                .disable_option_when(|_: Context, _: String, _: String| async {
                    Err(laravel::Error::msg("replaced predicate ran"))
                })
                .disable_option_when(disable)
                .into(),
            Select::new("callback")
                .multiple(true)
                .options(source)
                .disable_option_when(disable)
                .into(),
            Select::new("expression")
                .options(when(state("mode").is("empty"), Vec::new(), options()))
                .disable_option_when(disable)
                .into(),
            remote("remote").into(),
            remote("remotes").multiple(true).into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("mode").live(true)),
                    Select::new("local")
                        .options(options())
                        .disable_option_when(disable)
                        .into(),
                    remote("remote").into(),
                ])
                .into(),
        ],
    )])
}

fn regressions_page() -> Page {
    let options = || {
        vec![
            SelectOption::new("0", "Zero"),
            SelectOption::new("00", "Double zero"),
            SelectOption::new("01", "Leading one"),
            SelectOption::new("1", "One"),
        ]
    };
    let resolve = move |_: Context, _: Vec<String>| async move { Ok(options()) };
    let owners = |key: &str, order: [&'static str; 2]| {
        let mut schema = vec![
            Component::from(TextInput::new("mode").default("a").live(true)),
            TextInput::new("shared_extra").default("prefix").into(),
        ];
        for owner in order {
            schema.push(
                Section::new(owner)
                    .key(owner)
                    .state_path("shared")
                    .visible(move |context: Context| async move {
                        Ok(context.get_string("/mode").as_deref() == Some(owner))
                    })
                    .schema([
                        Component::from(TextInput::new("value")),
                        Repeater::new("groups")
                            .schema([Repeater::new("members").schema([TextInput::new("value")])])
                            .into(),
                    ])
                    .into(),
            );
        }
        recording(key, schema).fill_using(|_| async { Ok(json!({
            "mode": "a", "shared_extra": "prefix", "shared": {"value": "server", "groups": [{"members": [{"value": "nested-server"}]}]}
        })) })
    };
    let submission_owners = |key: &str, order: [&str; 2]| {
        let mut schema = vec![Component::from(
            TextInput::new("groups_extra").default("prefix"),
        )];
        for owner in order {
            let name = if owner == "kept" {
                "value"
            } else {
                "excluded_value"
            };
            schema.push(
                Repeater::new("groups")
                    .key(owner)
                    .submitted(owner == "kept")
                    .schema([
                        Component::from(TextInput::new(name).rules([Rule::min_length(3)])),
                        Repeater::new("members")
                            .schema([TextInput::new(name).rules([Rule::min_length(3)])])
                            .into(),
                    ])
                    .into(),
            );
        }
        recording(key, schema)
    };

    Page::new("regressions").content([
        Component::from(Form::new("partial").schema([
            Component::from(TextInput::new("mode").default("on").live(true)
                .partially_render_components_after_state_updated(["vault.secret", "vault.rows", "control"])
                .after_state_updated(|context: Context| async move {
                    context.set("secret", "changed-secret");
                    context.set("rows.0.secret", "changed-row");
                    context.set("control", "checked");
                    Ok(())
                })),
            Section::new("Vault").key("vault")
                .hidden(|context: Context| async move { Ok(context.get_string("mode").as_deref() != Some("on")) })
                .schema([
                    Component::from(TextInput::new("secret").default("server-secret")),
                    Repeater::new("rows").schema([TextInput::new("secret")]).into(),
                ]).into(),
            TextInput::new("control").default("control").into(),
        ]).fill_using(|_| async { Ok(json!({"rows": [{"secret": "server-row"}]})) })),
        owners("owners", ["a", "b"]).into(),
        owners("reversed", ["b", "a"]).into(),
        recording("identities", vec![
            Select::new("single").options(options()).live(true).into(),
            Select::new("multiple").multiple(true).options(options()).into(),
            Select::new("remote").get_search_results_using(move |_, _: String| async move { Ok(options()) }).get_option_labels_using(resolve).into(),
            Select::new("remotes").multiple(true).get_search_results_using(move |_, _: String| async move { Ok(options()) }).get_option_labels_using(resolve).into(),
        ]).fill_using(|_| async { Ok(json!({"single": "0", "multiple": ["0", "00", "01", "1"], "remote": "00", "remotes": ["0", "00", "01", "1"]})) }).into(),
        submission_owners("excluded", ["omitted", "kept"]).into(),
        submission_owners("excluded_reversed", ["kept", "omitted"]).into(),
        Form::new("account").into(),
        Form::new("account.profile").schema([TextInput::new("name").default("Ada")]).into(),
        dynamic_writer().into(),
        reload_failure().into(),
        reject_rows().into(),
    ])
}

fn reject_rows() -> Form {
    Form::new("reject_rows")
        .schema([Repeater::new("teams")
            .schema([Repeater::new("members").schema([TextInput::new("email")])])])
        .submit_using(|_, _: Value| async {
            Err(InvalidInput::new()
                .with("teams.0.members.1.email", "Already taken.")
                .with("teams.4.members.0.email", "Unknown team.")
                .into())
        })
}

fn reload_failure() -> Form {
    let saved = Arc::new(AtomicBool::new(false));
    let saving = Arc::clone(&saved);
    Form::new("reload_failure")
        .fill_using(move |_| {
            let saved = saved.load(Ordering::SeqCst);
            async move {
                if saved {
                    return Err(laravel::Error::msg("the saved form cannot reload"));
                }
                Ok(json!({}))
            }
        })
        .submit_using(move |_, _: Value| {
            saving.store(true, Ordering::SeqCst);
            async { Ok(()) }
        })
}

fn dynamic_writer() -> Form {
    Form::new("writer").schema([
        Component::from(TextInput::new("trigger").after_state_updated(
            |context: Context| async move {
                context.set("mode", context.get("trigger"));
                Ok(())
            },
        )),
        TextInput::new("mode").into(),
        TextInput::new("marker").into(),
        Section::new("Tools")
            .schema(|context: Context| async move {
                let mode = context.get_string("mode").unwrap_or_default();
                let tool = CustomComponent::new("tool", json!({}))
                    .key("tool")
                    .disabled(mode == "disabled");
                let tool = match mode.as_str() {
                    "missing" => tool,
                    "read" => tool.method("run", |_, _: IgnoredAny| async { Ok("read") }),
                    _ => tool.write_method("run", move |context: Context, _: IgnoredAny| {
                        let mode = mode.clone();
                        async move {
                            context.set("marker", mode.as_str());
                            Ok(mode)
                        }
                    }),
                };
                Ok(vec![tool.into()])
            })
            .into(),
    ])
}

fn expression_basics() -> Page {
    Page::new("expression-basics").content([recording(
        "form",
        vec![
            TextInput::new("mode").into(),
            TextInput::new("secret")
                .default("server-only")
                .hidden(true)
                .into(),
            TextInput::new("token")
                .required(true)
                .hidden(state("secret").is_filled())
                .into(),
            Section::new("Details")
                .key("details")
                .state_path("details")
                .visible(state("mode").is("on"))
                .schema([TextInput::new("email").email().required(true)])
                .into(),
        ],
    )])
}

fn expression_reads() -> Page {
    Page::new("expression-reads").content([Form::new("form").schema([
        Component::from(
            Section::new("Vault")
                .state_path("vault")
                .hidden(true)
                .schema([TextInput::new("pin").default("4321")]),
        ),
        TextInput::new("email")
            .email()
            .required(true)
            .hidden(state("vault").is(json!({"pin": "4321"})))
            .into(),
        Text::new(when(
            state("vault").is(json!({"pin": "4321"})),
            "exposed",
            "withheld",
        ))
        .key("audit")
        .into(),
        Section::new("Address")
            .state_path("address")
            .schema([TextInput::new("city").default("Paris")])
            .into(),
        Text::new(when(
            state("address").is_filled(),
            "container",
            "not a field",
        ))
        .key("container")
        .into(),
        Text::new(when(state("address.city").is("Paris"), "Paris", "other"))
            .key("city-report")
            .into(),
    ])])
}

/// A text input's affixes, fixed, from a closure and from an expression.
fn affixes_form() -> Component {
    Form::new("affixes")
        .schema([
            Component::from(TextInput::new("mode").live(true)),
            TextInput::new("fixed")
                .prefix("https://")
                .suffix(".com")
                .inline_suffix(true)
                .prefix_icon(filament::Heroicon::GlobeAlt)
                .prefix_icon_color(filament::Color::Success)
                .into(),
            TextInput::new("callback")
                .inline_suffix(true)
                .suffix_icon(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("on") {
                        "heroicon-check-circle".to_owned()
                    } else {
                        String::new()
                    })
                })
                .into(),
            TextInput::new("expression")
                .prefix(when(state("mode").is("on"), "€", ""))
                .inline_prefix(state("mode").is("on"))
                .into(),
        ])
        .into()
}

/// A text input's settings beyond its type, and types chosen by an expression and a closure.
fn text_input_settings_form() -> Component {
    recording(
        "settings",
        vec![
            TextInput::new("mode").live(true).into(),
            TextInput::new("code")
                .length(4)
                .input_mode("numeric")
                .autocomplete("one-time-code")
                .autocapitalize("off")
                .read_only(true)
                .into(),
            TextInput::new("name")
                .min_length(2)
                .max_length(5)
                .trim(true)
                .into(),
            TextInput::new("phone").tel().tel_regex("^[0-9]+$").into(),
            TextInput::new("contact")
                .input_type(when(
                    state("mode").is("on"),
                    InputType::Email,
                    InputType::Text,
                ))
                .into(),
            TextInput::new("amount")
                .input_type(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("on") {
                        InputType::Numeric
                    } else {
                        InputType::Text
                    })
                })
                .into(),
            TextInput::new("plain").input_type(InputType::Text).into(),
            TextInput::new("pin").numeric().max_length(3).into(),
        ],
    )
    .into()
}

/// The page for the `text-input` cases, whose models' datalist follows the manufacturer beside
/// them.
fn text_inputs() -> Page {
    let models = || {
        TextInput::new("model").datalist(|context: Context| async move {
            Ok(match context.get_string("manufacturer").as_deref() {
                Some("Ford") => vec!["Fiesta".to_owned(), "Focus".to_owned()],
                Some("Toyota") => vec!["Corolla".to_owned(), "Yaris".to_owned()],
                _ => Vec::new(),
            })
        })
    };

    Page::new("text-inputs").content([
        Form::new("clipboard")
            .schema([
                Component::from(TextInput::new("mode").live(true)),
                TextInput::new("defaults").into(),
                TextInput::new("fixed")
                    .copyable(true)
                    .copy_message("Reference copied")
                    .copy_message_duration(3500)
                    .into(),
                TextInput::new("callback")
                    .copyable(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() == Some("enabled"))
                    })
                    .copy_message(|context: Context| async move {
                        Ok(
                            if context.get_string("mode").as_deref() == Some("enabled") {
                                "Ready"
                            } else {
                                "Waiting"
                            }
                            .to_owned(),
                        )
                    })
                    .copy_message_duration(|context: Context| async move {
                        Ok(
                            if context.get_string("mode").as_deref() == Some("enabled") {
                                3000
                            } else {
                                1000
                            },
                        )
                    })
                    .into(),
                TextInput::new("expression")
                    .copyable(state("mode").is("enabled"))
                    .copy_message(when(state("mode").is("enabled"), "Ready", "Waiting"))
                    .copy_message_duration(when(state("mode").is("enabled"), 3000_usize, 1000))
                    .into(),
                TextInput::new("reset")
                    .copyable(|_: Context| async {
                        Err(laravel::Error::msg("replaced clipboard callback ran"))
                    })
                    .copy_message(|_: Context| async {
                        Err(laravel::Error::msg("replaced message callback ran"))
                    })
                    .copy_message_duration(|_: Context| async {
                        Err(laravel::Error::msg("replaced duration callback ran"))
                    })
                    .copyable(true)
                    .copy_message("")
                    .copy_message_duration(2000)
                    .into(),
                TextInput::new("disabled")
                    .copyable(true)
                    .copy_message("Kept")
                    .copy_message_duration(4000)
                    .copyable(false)
                    .disabled(true)
                    .into(),
            ])
            .into(),
        affixes_form(),
        text_input_settings_form(),
        Component::from(recording(
            "suggestions",
            vec![
                TextInput::new("manufacturer")
                    .datalist(["BMW", "Ford", "Toyota"])
                    .live(true)
                    .into(),
                models().into(),
                TextInput::new("notes").into(),
            ],
        )),
        accepting(
            "vehicles",
            vec![
                Repeater::new("cars")
                    .schema([
                        Component::from(TextInput::new("manufacturer").live(true)),
                        models().into(),
                    ])
                    .into(),
            ],
        )
        .into(),
    ])
}

/// Repeaters whose operations are restricted, decided for each item, or insert between items.
fn repeater_operations() -> Page {
    let rows = |names: &[&str]| json!({ "rows": names.iter().map(|name| json!({ "name": name })).collect::<Vec<_>>() });
    let fixed_rows = rows(&["Ada", "Grace"]);
    let between_rows = rows(&["A", "B", "C"]);

    Page::new("repeater-operations").content([
        Component::from(
            accepting(
                "defaults",
                vec![
                    Repeater::new("rows")
                        .schema([Component::from(TextInput::new("name"))])
                        .into(),
                ],
            )
            .fill_using(|_| async { Ok(json!({ "rows": [{ "name": "Ada" }] })) }),
        ),
        recording(
            "fixed",
            vec![
                Repeater::new("rows")
                    .addable(false)
                    .deletable(false)
                    .duplicable(false)
                    .reorderable(false)
                    .add_action_alignment(Alignment::End)
                    .schema([Component::from(TextInput::new("name"))])
                    .into(),
            ],
        )
        .fill_using(move |_| {
            let rows = fixed_rows.clone();
            async move { Ok(rows) }
        })
        .into(),
        accepting(
            "per_item",
            vec![
                TextInput::new("mode").into(),
                Repeater::new("rows")
                    .addable(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() != Some("closed"))
                    })
                    .deletable(|context: Context| async move {
                        Ok(context.get_string("status").as_deref() != Some("locked"))
                    })
                    .duplicable(state("status").is_not("locked"))
                    .schema([Component::from(TextInput::new("status"))])
                    .into(),
            ],
        )
        .fill_using(|_| async {
            Ok(json!({ "rows": [{ "status": "open" }, { "status": "locked" }] }))
        })
        .into(),
        accepting(
            "between",
            vec![
                Repeater::new("rows")
                    .add_between(true)
                    .add_between_action_label("Add a row here")
                    .max_items_for_processing(4)
                    .after_state_updated(|context: Context| async move {
                        context.set("touched", "yes");
                        Ok(())
                    })
                    .schema([Component::from(TextInput::new("name").default("New"))])
                    .into(),
                TextInput::new("touched").into(),
            ],
        )
        .fill_using(move |_| {
            let rows = between_rows.clone();
            async move { Ok(rows) }
        })
        .into(),
    ])
}

/// Simple repeaters, each item holding one field: a text input, simple repeaters inside one, a
/// custom field, and one whose items a hook sets.
fn repeater_simple() -> Page {
    Page::new("repeater-simple").content([
        recording(
            "emails",
            vec![
                Repeater::new("emails")
                    .simple(TextInput::new("email").email().required(true))
                    .max_items_for_processing(3)
                    .into(),
            ],
        )
        .fill_using(|_| async { Ok(json!({ "emails": ["dan@example.com", "ryan@example.com"] })) }),
        recording(
            "matrix",
            vec![
                Repeater::new("rows")
                    .simple(Repeater::new("cells").simple(TextInput::new("cell")))
                    .into(),
            ],
        )
        .fill_using(|_| async { Ok(json!({ "rows": [["a", "b"], ["c"]] })) }),
        recording(
            "ratings",
            vec![Repeater::new("ratings").simple(Stars::new("stars")).into()],
        )
        .fill_using(|_| async { Ok(json!({ "ratings": [4, 5] })) }),
        recording(
            "hooked",
            vec![
                TextInput::new("seed")
                    .live(true)
                    .after_state_updated(|context: Context| async move {
                        context.set("tags", json!([{ "tag": context.get("seed") }]));
                        Ok(())
                    })
                    .into(),
                Repeater::new("tags").simple(TextInput::new("tag")).into(),
            ],
        ),
        recording(
            "paths",
            vec![
                Repeater::new("emails")
                    .simple(TextInput::new("contact.email"))
                    .into(),
                Repeater::new("rows")
                    .simple(Repeater::new("meta.cells").simple(TextInput::new("value.cell")))
                    .into(),
                Repeater::new("contacts")
                    .simple(TextInput::new("obsolete"))
                    .schema(|_| async { Ok(vec![Component::from(TextInput::new("email"))]) })
                    .into(),
                Repeater::new("tags")
                    .schema(|_| async {
                        Err::<Vec<Component>, _>(laravel::Error::msg(
                            "The replaced schema callback ran.",
                        ))
                    })
                    .simple(TextInput::new("tag"))
                    .into(),
            ],
        )
        .fill_using(|_| async {
            Ok(json!({
                "emails": ["first@example.com", "second@example.com"],
                "rows": [["north", "east"], ["south"]],
                "contacts": [{"email": "alpha@example.com"}, {"email": "beta@example.com"}],
                "tags": ["red", "blue"]
            }))
        }),
    ])
}

fn custom_colors() -> Form {
    Form::new("styling").schema([
        Component::from(TextInput::new("mode")),
        Text::new("Fixed")
            .color(Color::named("navy"))
            .size(TextSize::Large)
            .weight(FontWeight::Bold)
            .badge(true)
            .into(),
        Text::new("Callback")
            .color(|context: Context| async move {
                Ok(if context.get_string("mode").as_deref() == Some("brand") {
                    Color::named("brand")
                } else {
                    Color::Indigo
                })
            })
            .into(),
        Text::new("Expression")
            .color(when(
                state("mode").is("brand"),
                Color::named("brand"),
                Color::named("navy"),
            ))
            .into(),
        Text::new("Reset")
            .color(|_: Context| async {
                Err(laravel::Error::msg("the replaced color callback ran"))
            })
            .color(Color::Gray)
            .badge(true)
            .badge(false)
            .into(),
    ])
}

fn text_colors() -> Form {
    Form::new("styling").schema([
        Component::from(TextInput::new("status")),
        Section::new("Publication")
            .key("article")
            .state_path("article")
            .schema([
                Component::from(TextInput::new("status")),
                Text::new("Default").into(),
                Text::new("Published")
                    .color(Color::Success)
                    .size(TextSize::Large)
                    .weight(FontWeight::Bold)
                    .badge(true)
                    .into(),
                Text::new(when(state("status").is("published"), "Published", "Draft"))
                    .color(when(
                        state("status").is("published"),
                        Color::Success,
                        Color::Warning,
                    ))
                    .size(when(
                        state("status").is("published"),
                        TextSize::ExtraLarge,
                        TextSize::ExtraSmall,
                    ))
                    .weight(when(
                        state("status").is("published"),
                        FontWeight::SemiBold,
                        FontWeight::Medium,
                    ))
                    .badge(state("status").is("published"))
                    .hidden(state("status").is("hidden"))
                    .into(),
                Text::new("Server color")
                    .color(|context: Context| async move {
                        Ok(
                            if context.get_string("status").as_deref() == Some("published") {
                                Color::Success
                            } else {
                                Color::Danger
                            },
                        )
                    })
                    .into(),
                Text::new("Secret").color(Color::Danger).hidden(true).into(),
                Text::new("Server typography")
                    .size(|context: Context| async move {
                        Ok(
                            if context.get_string("status").as_deref() == Some("published") {
                                TextSize::Medium
                            } else {
                                TextSize::Large
                            },
                        )
                    })
                    .weight(|context: Context| async move {
                        Ok(
                            if context.get_string("status").as_deref() == Some("published") {
                                FontWeight::Bold
                            } else {
                                FontWeight::Normal
                            },
                        )
                    })
                    .badge(|context: Context| async move {
                        Ok(context.get_string("status").as_deref() == Some("published"))
                    })
                    .into(),
                Text::new("Reset")
                    .color(|_: Context| async {
                        Err(laravel::Error::msg("replaced color evaluated"))
                    })
                    .color(Color::Gray)
                    .size(|_: Context| async {
                        Err(laravel::Error::msg("replaced size evaluated"))
                    })
                    .size(TextSize::Small)
                    .weight(|_: Context| async {
                        Err(laravel::Error::msg("replaced weight evaluated"))
                    })
                    .weight(FontWeight::Normal)
                    .badge(|_: Context| async {
                        Err(laravel::Error::msg("replaced badge evaluated"))
                    })
                    .badge(false)
                    .into(),
            ])
            .into(),
    ])
}

fn record_items() -> Page {
    Page::new("record-items").content([recording(
        "form",
        vec![
            Repeater::new("notes")
                .record_identity(true)
                .duplicable(state("body").is_not("locked"))
                .after_state_updated(|context| async move {
                    if context.request().header("x-record-items-replace") == Some("true") {
                        context.set(
                            "notes",
                            json!([{"_record": 13, "body": "First", "parts": [{"_record": 22, "body": "Nested"}]}]),
                        );
                    }
                    Ok(())
                })
                .disabled(|context: Context| async move {
                    Ok(context.request().header("x-record-items-locked") == Some("true"))
                })
                .submitted_when_disabled(true)
                .schema([
                    Component::from(
                        TextInput::new("body")
                            .required(true)
                            .disabled(protected_items)
                            .submitted_when_disabled(true),
                    ),
                    Repeater::new("parts")
                        .record_identity(true)
                        .disabled(|context: Context| async move {
                            Ok(context.request().header("x-record-parts-protected") == Some("true"))
                        })
                        .submitted_when_disabled(true)
                        .schema([TextInput::new("body")
                            .disabled(protected_items)
                            .submitted_when_disabled(true)])
                        .into(),
                    TextEntry::new("status")
                        .state(when(state("_record").is_filled(), "Existing", "New"))
                        .into(),
                ])
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({"notes": [
            {"_record": 7, "body": "First", "parts": [{"_record": 21, "body": "Nested"}]},
            {"_record": 13, "body": "Second", "parts": []}
        ]}))
    })])
}

async fn protected_items(context: Context) -> laravel::Result<bool> {
    Ok(context.request().header("x-record-items-protected") == Some("true"))
}

/// The forms of the cases' areas, after the shared ones, in the order the cases expect them.
fn area_forms() -> Vec<Component> {
    let mut forms: Vec<Component> = vec![
        partial().into(),
        dynamic().into(),
        nested().into(),
        submission().into(),
        limits().into(),
        custom().into(),
        rejecting().into(),
        converted().into(),
        strict().into(),
        quiet().into(),
    ];
    forms.extend(guarded_forms());
    forms.extend([plans().into(), amounts().into()]);
    forms.extend(security_forms());
    forms.push(teams().into());
    forms.push(addresses().into());
    forms.push(lifecycle().into());

    forms
}

fn lifecycle() -> Form {
    Form::new("lifecycle")
        .fill_using(|_| async { Ok(json!({ "name": "  Harbor  " })) })
        .schema(
            [
                (TextInput::new("name").default("unused"), true),
                (TextInput::new("fallback").default("  Default  "), true),
                (
                    TextInput::new("editable")
                        .default("  Editable  ")
                        .after_state_updated(|context| async move {
                            context.set(
                                "trace",
                                format!(
                                    "old={},value={}",
                                    context.old().as_str().unwrap_or_default(),
                                    context.get_string("editable").unwrap_or_default(),
                                ),
                            );
                            Ok(())
                        }),
                    false,
                ),
                (TextInput::new("trace").default("  Trace  "), false),
            ]
            .map(|(field, protected)| {
                field
                    .disabled(protected)
                    .submitted_when_disabled(protected)
                    .fill_using(|_, value| async move {
                        Ok(Value::from(format!(
                            "filled:{}",
                            value.as_str().unwrap_or_default().trim().to_lowercase()
                        )))
                    })
                    .submit_using(|_, value| async move {
                        Ok(Value::from(format!(
                            "sent:{}",
                            value.as_str().unwrap_or_default()
                        )))
                    })
            }),
        )
        .submit_using(|_, values: Value| async move {
            Err(InvalidInput::new()
                .with("name", values["name"].as_str().expect("name"))
                .with("fallback", values["fallback"].as_str().expect("fallback"))
                .with("editable", values["editable"].as_str().expect("editable"))
                .with("trace", values["trace"].as_str().expect("trace"))
                .into())
        })
}

/// Application rules beside built-in validation: custom messages and attributes, a conditional
/// rule, a sibling inside a repeater item, a custom rule, and fields left out of the submission.
fn validation() -> Form {
    recording(
        "validation",
        vec![
            TextInput::new("username")
                .required(true)
                .max_length(20)
                .rules([Rule::alpha_dash().message("Use letters, numbers, dashes or underscores.")])
                .validation_attribute("login name")
                .into(),
            TextInput::new("nickname")
                .required(true)
                .validation_attribute("handle")
                .validation_messages([("required", "We need your :attribute.")])
                .into(),
            TextInput::new("plan").into(),
            TextInput::new("seats")
                .rules(|context: Context| async move {
                    Ok(if context.get_string("plan").as_deref() == Some("team") {
                        vec![Rule::required()]
                    } else {
                        Vec::new()
                    })
                })
                .into(),
            Repeater::new("members")
                .schema([
                    TextInput::new("email"),
                    TextInput::new("confirm_email")
                        .rules([Rule::same("email").message("The emails must match.")]),
                ])
                .into(),
            TextInput::new("code")
                .rules([Rule::custom(NotAdmin)])
                .label("Code")
                .into(),
            TextInput::new("token")
                .submitted(false)
                .validated(false)
                .rules([Rule::min_length(10)])
                .into(),
            TextInput::new("pin")
                .submitted(false)
                .rules([Rule::min_length(4)])
                .into(),
            TextInput::new("lead")
                .rules([
                    Rule::same("members.k1.email").message("The lead must match the first member.")
                ])
                .into(),
        ],
    )
}

/// Rule shortcuts, with paths relative to the field's container, up a level and from the form,
/// and a message replaced by rule name.
fn validation_shortcuts() -> Form {
    recording(
        "shortcuts",
        vec![
            TextInput::new("type").into(),
            TextInput::new("email").into(),
            Section::new("Billing")
                .state_path("billing")
                .schema([
                    TextInput::new("company").required_if("../type", "business"),
                    TextInput::new("contact_email").different("/email"),
                    TextInput::new("confirmation").same("/email"),
                ])
                .into(),
            TextInput::new("username")
                .alpha_dash()
                .starts_with(["user_"])
                .validation_messages([("starts_with", "Start with user_.")])
                .into(),
            TextInput::new("status")
                .one_of(["draft", "published"])
                .into(),
            TextInput::new("code").regex("^[A-Z]{3}$").into(),
            TextInput::new("slug").not_one_of(["admin"]).into(),
            TextInput::new("min_price").numeric().into(),
            TextInput::new("max_price").numeric().gt("min_price").into(),
            Select::new("kinds")
                .multiple(true)
                .options([("", "None"), ("a", "A")])
                .one_of(["a"])
                .into(),
            Repeater::new("teams")
                .schema([Select::new("codes")
                    .multiple(true)
                    .options([("1", "One"), ("01", "Zero one")])
                    .distinct()])
                .into(),
        ],
    )
}

/// Rejects the value `admin`.
struct NotAdmin;

impl ValidationRule for NotAdmin {
    fn validate(
        &self,
        field: &RuleField<'_>,
    ) -> impl Future<Output = Result<(), RuleError>> + Send {
        future::ready(match field.value.and_then(|value| value.as_str()) {
            Some("admin") => Err(field.reject(":attribute can't be admin.")),
            _ => Ok(()),
        })
    }
}

fn lock_resolution() -> Component {
    recording(
        "lock_resolution",
        vec![
            TextInput::new("status")
                .default("draft")
                .disabled(|context: Context| async move {
                    Ok(context.get_string("status").as_deref() == Some("approved"))
                })
                .after_state_updated(|context: Context| async move {
                    context.set("status", "approved");
                    Ok(())
                })
                .into(),
            TextInput::new("secret")
                .default("visible")
                .hidden(|context: Context| async move {
                    Ok(context.get_string("secret").as_deref() == Some("hidden"))
                })
                .into(),
            TextInput::new("first")
                .default("off")
                .disabled(|context: Context| async move {
                    Ok(context.get_string("second").as_deref() == Some("on"))
                })
                .into(),
            TextInput::new("second")
                .default("off")
                .disabled(|context: Context| async move {
                    Ok(context.get_string("first").as_deref() == Some("on"))
                })
                .into(),
            TextInput::new("plan").hidden(true).into(),
            TextInput::new("nickname")
                .disabled(|context: Context| async move {
                    Ok(context.get_string("plan").as_deref() != Some("pro"))
                })
                .into(),
            CustomComponent::new("tool", json!({}))
                .key("approver")
                .write_method("approve", |context: Context, _: IgnoredAny| async move {
                    context.set("status", "approved");
                    Ok(())
                })
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({"plan": "pro", "nickname": "old"})) })
    .into()
}

/// `b` is protected only once `a` holds its server value, so `x`'s default must come from the settled pass.
fn settled_defaults(key: &str, hidden_sibling: bool, via_helper: bool) -> Form {
    let source = if via_helper {
        "../../helper"
    } else {
        "../../b"
    };
    let x = TextInput::new("x").submitted_when_disabled(true).default(
        move |context: Context| async move {
            Ok(format!(
                "x-from-{}",
                context.get_string(source).unwrap_or_default()
            ))
        },
    );
    let items: Vec<Component> = if hidden_sibling {
        vec![
            TextInput::new("y").hidden(true).into(),
            x.disabled(|context: Context| async move {
                Ok(context.get_string("../../a").as_deref() == Some("real"))
            })
            .into(),
        ]
    } else {
        vec![x.disabled(true).into()]
    };

    let mut schema: Vec<Component> = vec![
        TextInput::new("a")
            .hidden(true)
            .submitted_when_hidden(true)
            .into(),
        TextInput::new("b")
            .disabled(|context: Context| async move {
                Ok(context.get_string("a").as_deref() == Some("real"))
            })
            .submitted_when_disabled(true)
            .into(),
    ];
    if via_helper {
        schema.push(
            TextInput::new("helper")
                .default(|context: Context| async move {
                    Ok(context.get_string("b").unwrap_or_default())
                })
                .into(),
        );
    }
    schema.extend::<[Component; 3]>([
        Repeater::new("items").schema(items).into(),
        TextInput::new("trigger")
            .after_state_updated(|context: Context| async move {
                let seen = context.get_string("items.n1.x").unwrap_or_default();
                context.set("seen", seen);
                Ok(())
            })
            .into(),
        TextInput::new("seen").into(),
    ]);

    recording(key, schema).fill_using(|_| async { Ok(json!({ "a": "real", "b": "server" })) })
}

fn sections() -> Page {
    Page::new("sections").content([
        Component::from(Section::new("Default")),
        Section::new("").description("Description only").into(),
        Section::new("Billing")
            .heading_level(HeadingLevel::H3)
            .aside(true)
            .into(),
        Section::new("Reset")
            .heading_level(|_| async { Err(laravel::Error::msg("replaced heading level ran")) })
            .heading_level(HeadingLevel::H2)
            .aside(|_| async { Err(laravel::Error::msg("replaced aside ran")) })
            .aside(false)
            .into(),
        Section::new("Styled")
            .label("Account")
            .icon(Heroicon::CreditCard)
            .icon_color(Color::Primary)
            .icon_size(IconSize::Medium)
            .aside(true)
            .content_before(true)
            .compact(true)
            .secondary(true)
            .divided(true)
            .contained(false)
            .into(),
        Section::new("Unstyled")
            .label(|_| async { Err(laravel::Error::msg("replaced label ran")) })
            .label("")
            .icon(|_| async { Err(laravel::Error::msg("replaced icon ran")) })
            .icon("")
            .content_before(|_| async { Err(laravel::Error::msg("replaced content before ran")) })
            .content_before(false)
            .compact(|_| async { Err(laravel::Error::msg("replaced compact ran")) })
            .compact(false)
            .secondary(|_| async { Err(laravel::Error::msg("replaced secondary ran")) })
            .secondary(false)
            .divided(|_| async { Err(laravel::Error::msg("replaced divided ran")) })
            .divided(false)
            .contained(|_| async { Err(laravel::Error::msg("replaced contained ran")) })
            .contained(true)
            .into(),
        Section::new("Blank")
            .icon(|_| async { Ok(String::new()) })
            .into(),
        Section::new("Server")
            .icon(|_| async { Ok("heroicon-credit-card".to_owned()) })
            .icon_color(|_| async { Ok(Color::Indigo) })
            .icon_size(|_| async { Ok(IconSize::Small) })
            .compact(|_| async { Ok(true) })
            .contained(|_| async { Ok(false) })
            .into(),
        Section::new("Positions")
            .key("positions")
            .label("Owner")
            .after_header([Text::new("After header")])
            .footer([Text::new("Footer")])
            .before_label([Text::new("Before label")])
            .after_label([Text::new("After label")])
            .above_content([Text::new("Above content")])
            .below_content([Text::new("Below content")])
            .into(),
        Form::new("presentation")
            .schema([
                Component::from(TextInput::new("layout").default("card").live(true)),
                Section::new("Billing")
                    .key("expression")
                    .heading(when(state("layout").is("headerless"), "", "Billing"))
                    .heading_level(when(
                        state("layout").is("aside"),
                        HeadingLevel::H4,
                        HeadingLevel::H3,
                    ))
                    .aside(state("layout").is("aside"))
                    .schema([TextInput::new("name").default("Ada")])
                    .into(),
                Section::new("Notes")
                    .key("callback")
                    .heading_level(|context: Context| async move {
                        Ok(
                            if context.get_string("layout").as_deref() == Some("aside") {
                                HeadingLevel::H5
                            } else {
                                HeadingLevel::H2
                            },
                        )
                    })
                    .aside(|context: Context| async move {
                        Ok(context.get_string("layout").as_deref() == Some("aside"))
                    })
                    .into(),
            ])
            .into(),
    ])
}

fn unordered_list() -> Page {
    Page::new("unordered-list").content([
        Component::from(UnorderedList::new()),
        UnorderedList::new()
            .size(TextSize::Medium)
            .columns(2)
            .schema([Text::new("Terms")])
            .into(),
        recording(
            "plan",
            vec![
                UnorderedList::new()
                    .size(|context: Context| async move {
                        Ok(if context.get("tier") == "plus" {
                            TextSize::Large
                        } else {
                            TextSize::ExtraSmall
                        })
                    })
                    .schema([TextInput::new("tier")
                        .default("basic")
                        .required(true)
                        .live(true)])
                    .into(),
                UnorderedList::new()
                    .key("benefits")
                    .size(when(
                        state("tier").is("plus"),
                        TextSize::ExtraLarge,
                        TextSize::Small,
                    ))
                    .schema(|context: Context| async move {
                        let reports = Text::new("Reports <CSV>")
                            .key("reports")
                            .size(TextSize::Large)
                            .hidden(state("tier").is("trial"));
                        let access =
                            CustomComponent::new("wrap", ())
                                .key("access")
                                .schema([Text::new(|context: Context| async move {
                                    let tier = context.get_string("tier").unwrap_or_default();
                                    Ok(format!("Access: {tier}"))
                                })
                                .key("label")]);

                        Ok(match context.get_string("tier").as_deref() {
                            Some("none") => vec![],
                            Some("plus") => vec![access.into(), reports.into()],
                            _ => vec![reports.into(), access.into()],
                        })
                    })
                    .into(),
            ],
        )
        .into(),
    ])
}

fn section_collapse() -> Page {
    Page::new("section-collapse").content([recording(
        "collapse",
        vec![
            TextInput::new("mode").default("closed").live(true).into(),
            Section::new("Fixed")
                .key("fixed")
                .collapsible(true)
                .collapsed(true)
                .persist_collapsed(true)
                .after_header([TextInput::new("note").default("Header").required(true)])
                .schema([TextInput::new("name")
                    .default("Ada")
                    .fill_using(|_, value: Value| async move {
                        Ok(json!(format!(
                            "Filled {}",
                            value.as_str().unwrap_or_default()
                        )))
                    })
                    .required(true)])
                .footer([TextInput::new("note").default("Footer").required(true)])
                .into(),
            Section::new("Initial only")
                .collapsed(true)
                .collapsible(false)
                .into(),
            Section::new("Toggle only")
                .collapsible(true)
                .collapsed(false)
                .into(),
            Section::new("Reset")
                .collapsible(|_| async { Err(laravel::Error::msg("replaced collapsible ran")) })
                .collapsible(false)
                .collapsed(|_| async { Err(laravel::Error::msg("replaced collapsed ran")) })
                .collapsed(false)
                .persist_collapsed(|_| async {
                    Err(laravel::Error::msg("replaced persistence ran"))
                })
                .persist_collapsed(false)
                .into(),
            Section::new("Implied").collapsed(true).into(),
            Section::new("Expression")
                .key("expression")
                .collapsible(state("mode").is("closed"))
                .collapsed(state("mode").is("closed"))
                .persist_collapsed(state("mode").is("closed"))
                .into(),
            Section::new("Callback")
                .key("callback")
                .collapsible(|context: Context| async move {
                    Ok(context.get_string("mode").as_deref() == Some("closed"))
                })
                .collapsed(|context: Context| async move {
                    Ok(context.get_string("mode").as_deref() == Some("closed"))
                })
                .persist_collapsed(|context: Context| async move {
                    Ok(context.get_string("mode").as_deref() == Some("closed"))
                })
                .into(),
        ],
    )])
}

/// A form whose submit handler keeps the values it receives, and whose last component, a text
/// keyed `received`, lists them: each by its path, sorted, with its JSON value.
fn field_bases() -> Page {
    Page::new("field-bases").content([recording(
        "bases",
        vec![
            TextInput::new("title")
                .live(true)
                .extra_input_attributes([("data-kind", "title"), ("class", "one")])
                .merge_extra_input_attributes([("class", "two"), ("spellcheck", "false")])
                .after_state_updated(|context: Context| async move {
                    let title = context.get_string("title").unwrap_or_default();
                    context.set("first", format!("first:{title}"));
                    Ok(())
                })
                .after_state_updated(|context: Context| async move {
                    let title = context.get_string("title").unwrap_or_default();
                    context.set("second", format!("second:{title}"));
                    Ok(())
                })
                .into(),
            TextInput::new("first").into(),
            TextInput::new("second").into(),
            TextInput::new("code")
                .extra_input_attributes([("data-replaced", "yes")])
                .extra_input_attributes([("inputmode", "numeric")])
                .rules([Rule::min_length(3)])
                .rules([Rule::max_length(5)])
                .into(),
        ],
    )])
}

fn recording(key: &str, schema: Vec<Component>) -> Form {
    recording_into(key, schema, Arc::default())
}

fn recording_into(
    key: &str,
    mut schema: Vec<Component>,
    received: Arc<Mutex<Option<Value>>>,
) -> Form {
    let listed = Arc::clone(&received);

    schema.push(
        Text::new("")
            .key("received")
            .content(move |_: Context| {
                let values = listed.lock().expect("lock").clone();
                async move {
                    Ok(values.map_or_else(
                        || "Nothing received".to_owned(),
                        |values| received_paths(&values),
                    ))
                }
            })
            .into(),
    );

    Form::new(key)
        .schema(schema)
        .submit_using(move |_, values: Value| {
            *received.lock().expect("lock") = Some(values);
            async { Ok(()) }
        })
}

/// The values in `values` by path, sorted, as `path: value`, joined with commas.
fn received_paths(values: &Value) -> String {
    fn flatten(path: &str, value: &Value, lines: &mut Vec<String>) {
        let join = |key: &str| {
            if path.is_empty() {
                key.to_owned()
            } else {
                format!("{path}.{key}")
            }
        };

        match value {
            Value::Object(values) if !values.is_empty() => {
                for (key, value) in values {
                    flatten(&join(key), value, lines);
                }
            }
            Value::Array(values) if !values.is_empty() => {
                for (index, value) in values.iter().enumerate() {
                    flatten(&join(&index.to_string()), value, lines);
                }
            }
            _ => lines.push(format!("{path}: {value}")),
        }
    }

    let mut lines = Vec::new();

    for (key, value) in values.as_object().into_iter().flatten() {
        flatten(key, value, &mut lines);
    }

    lines.sort();
    lines.join(", ")
}

/// Live fields that render only some components, and one that renders the whole form.
fn partial() -> Form {
    Form::new("partial")
        .schema([
            Component::from(
                TextInput::new("country")
                    .live(true)
                    .partially_render_components_after_state_updated(["city"]),
            ),
            TextInput::new("region")
                .live(true)
                .partially_render_after_state_updated(true)
                .into(),
            TextInput::new("city").into(),
            TextInput::new("name").live(true).into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

fn dynamic_items() -> Page {
    Page::new("dynamic-items").content([recording(
        "items",
        vec![
            TextInput::new("prefix").default("root").into(),
            Repeater::new("rows")
                .add_between(true)
                .gap(true)
                .dense(true)
                .schema(|context: Context| async move {
                    let kind = context.get_string("kind").unwrap_or_default();
                    if kind == "duplicate-key" {
                        return Ok(Schema::new([
                            TextInput::new("same"),
                            TextInput::new("same"),
                        ]));
                    }
                    if kind == "overlap" {
                        return Ok(Schema::new([
                            TextInput::new("value"),
                            TextInput::new("value.child"),
                        ]));
                    }
                    let parts =
                        Checklist {
                            field: FieldBase::new("checklist", "parts"),
                            schema: Prop::from(|context: Context| async move {
                                Ok(Schema::new(vec![
                                    Component::from(TextInput::new("value").default(
                                        context.get_string("../../kind").unwrap_or_default(),
                                    )),
                                    Text::new(format!(
                                        "{}:{}",
                                        context.item_key().unwrap_or_default(),
                                        context.item_index().unwrap_or_default()
                                    ))
                                    .key("position")
                                    .into(),
                                ]))
                            }),
                        };
                    Ok(Schema::new(vec![
                        Component::from(
                            TextInput::new("kind")
                                .default("person")
                                .live(true)
                                .after_state_updated(|context: Context| async move {
                                    if context.get_string("kind").as_deref() == Some("hook") {
                                        context.set("kind", "company");
                                    }
                                    Ok(())
                                }),
                        ),
                        Text::new(format!(
                            "{}:{}:{}",
                            context.item_key().unwrap_or_default(),
                            context.item_index().unwrap_or_default(),
                            context.get_string("../../prefix").unwrap_or_default()
                        ))
                        .key("position")
                        .into(),
                        if kind == "company" {
                            TextInput::new("company")
                                .default("Acme")
                                .required(true)
                                .helper_text(|context: Context| async move {
                                    Ok(context.get_string("company").unwrap_or_default())
                                })
                                .into()
                        } else {
                            TextInput::new("name")
                                .default("Ada")
                                .required(true)
                                .helper_text(|context: Context| async move {
                                    Ok(context.get_string("name").unwrap_or_default())
                                })
                                .into()
                        },
                        parts.into(),
                    ])
                    .columns(if kind == "company" { 2 } else { 1 })
                    .gap(false))
                })
                .into(),
        ],
    )])
}

/// A section whose fields follow the type.
fn dynamic() -> Form {
    recording(
        "dynamic",
        vec![
            Component::from(
                Select::new("type")
                    .options([("person", "Person"), ("company", "Company")])
                    .live(true),
            ),
            Section::new("Details")
                .key("details")
                .schema([TextInput::new("duplicate"), TextInput::new("duplicate")])
                .schema(|context: Context| async move {
                    Ok(
                        if context.get_string("type").as_deref() == Some("company") {
                            vec![
                                Component::from(TextInput::new("company_name").required(true)),
                                TextInput::new("vat").default("GB").into(),
                            ]
                        } else {
                            vec![Component::from(TextInput::new("first_name").required(true))]
                        },
                    )
                })
                .into(),
        ],
    )
}

/// A section with a state path, whose field's hook reads relative and absolute paths, and whose
/// own hook reads what the field's set.
fn nested() -> Form {
    recording(
        "nested",
        vec![
            Component::from(TextInput::new("country")),
            Section::new("Address")
                .key("address")
                .state_path("address")
                .after_state_updated(|context: Context| async move {
                    let postcode = context.get_string("/address.postcode").unwrap_or_default();
                    context.set("/summary", format!("After {postcode}"));

                    Ok(())
                })
                .schema([
                    Component::from(TextInput::new("country")),
                    TextInput::new("city")
                        .required(true)
                        .after_state_updated(|context: Context| async move {
                            let read = |path: &str| context.get_string(path).unwrap_or_default();
                            let postcode = format!(
                                "{} {} {} {}",
                                read("city"),
                                read("country"),
                                read("../country"),
                                read("/country")
                            );
                            context.set("postcode", postcode);

                            Ok(())
                        })
                        .into(),
                    TextInput::new("postcode").into(),
                ])
                .into(),
            TextInput::new("summary").into(),
        ],
    )
}

/// Fields that choose whether, and what, they submit.
fn submission() -> Form {
    recording(
        "submission",
        vec![
            Component::from(TextInput::new("password").required(true).submitted(false)),
            TextInput::new("token")
                .hidden(value(true).is_true())
                .submitted_when_hidden(true)
                .into(),
            TextInput::new("pin")
                .hidden(true)
                .submitted_when_hidden(true)
                .into(),
            TextInput::new("plan")
                .disabled(true)
                .submitted_when_disabled(true)
                .into(),
            TextInput::new("email")
                .submit_using(|_, value: Value| async move {
                    if let Some(text) = value.as_str() {
                        return Ok(Value::from(text.to_lowercase()));
                    }

                    Ok(value)
                })
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "plan": "free", "pin": "1234" })) })
}

/// Repeaters that hold at most 2 items, and 4 together.
fn limits() -> Form {
    Form::new("limits")
        .max_items_for_processing(4)
        .schema([
            Component::from(
                Repeater::new("members")
                    .max_items_for_processing(2)
                    .schema([Component::from(TextInput::new("name"))]),
            ),
            Repeater::new("notes")
                .schema([Component::from(TextInput::new("text"))])
                .into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// Custom components with a reading method, `peek`, which returns the name, and a writing one,
/// `fill`, each of which sets the name.
fn custom() -> Form {
    let tool = |key: &str| {
        CustomComponent::new("tool", json!({}))
            .key(key)
            .method("peek", |context: Context, _: IgnoredAny| async move {
                let name = context.get("name");
                context.set("name", "Changed");

                Ok(name)
            })
            .write_method("fill", |context: Context, _: IgnoredAny| async move {
                context.set("name", "Filled");

                Ok(())
            })
    };

    Form::new("custom")
        .schema([
            Component::from(TextInput::new("name")),
            tool("tool").into(),
            tool("locked_tool").disabled(true).into(),
            tool("hidden_tool").hidden(true).into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// A form whose submit handler rejects every name.
fn rejecting() -> Form {
    Form::new("rejecting")
        .schema([TextInput::new("name")])
        .submit_using(|_, _: Value| async {
            Err::<(), _>(
                InvalidInput::new()
                    .with("name", "The name is taken.")
                    .into(),
            )
        })
}

/// A form filled with numbers for selects, and a list for a repeater.
fn converted() -> Form {
    Form::new("converted")
        .fill_using(|_| async {
            Ok(json!({ "count": 3, "ids": [1, 2], "members": [{ "name": "Ada" }, { "name": "Grace" }] }))
        })
        .schema([
            Component::from(Select::new("count").options([("3", "Three")])),
            Select::new("ids")
                .multiple(true)
                .options([("1", "One"), ("2", "Two")])
                .into(),
            Repeater::new("members")
                .schema([Component::from(TextInput::new("name"))])
                .into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// The values of `strict()`, which need the secret it never submits.
#[derive(Deserialize)]
#[expect(dead_code, reason = "only decoding them matters")]
struct Strict {
    name: Option<String>,
    secret: String,
}

/// A form whose submit handler's type needs a hidden field.
fn strict() -> Form {
    Form::new("strict")
        .schema([
            Component::from(TextInput::new("name")),
            TextInput::new("secret").hidden(true).into(),
        ])
        .submit_using(|_, _: Strict| async { Ok(()) })
}

/// A field without a hook, and disabled fields whose hooks note that they ran.
fn quiet() -> Form {
    let touch = |name: &'static str| {
        move |context: Context| async move {
            context.set("/touched", name);

            Ok(())
        }
    };

    recording(
        "quiet",
        vec![
            Component::from(TextInput::new("plain")),
            TextInput::new("locked")
                .disabled(true)
                .submitted_when_disabled(true)
                .after_state_updated(touch("locked"))
                .into(),
            Section::new("Locked")
                .disabled(true)
                .schema([Component::from(
                    TextInput::new("inner")
                        .submitted_when_disabled(true)
                        .after_state_updated(touch("inner")),
                )])
                .into(),
            TextInput::new("touched").into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "locked": "kept", "inner": "kept" })) })
}

/// The `guarded()` forms, with `approved` hidden by a fixed value, a closure, a section hidden
/// by a fixed value, and an expression.
fn guarded_forms() -> [Component; 4] {
    [
        guarded("guarded_fixed", |approved| approved.hidden(true).into()).into(),
        guarded("guarded_closure", |approved| {
            approved.hidden(|_: Context| async { Ok(true) }).into()
        })
        .into(),
        guarded("guarded_section", |approved| {
            Section::new("Approval")
                .hidden(true)
                .schema([Component::from(approved)])
                .into()
        })
        .into(),
        guarded("guarded_expression", |approved| {
            approved.hidden(value(true).is_true()).into()
        })
        .into(),
    ]
}

/// A form whose `approved` field, which `place` hides, decides whether the payout is disabled,
/// and so whether it submits the server's value.
fn guarded(key: &str, place: impl FnOnce(TextInput) -> Component) -> Form {
    recording(
        key,
        vec![
            place(TextInput::new("approved").submitted_when_hidden(true)),
            TextInput::new("payout")
                .disabled(state("approved").is_blank())
                .submitted_when_disabled(true)
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "approved": "", "payout": "safe" })) })
}

/// A repeater whose limit a closure works out from the state, which the browser sends.
fn plans() -> Form {
    Form::new("plans")
        .schema([
            Component::from(TextInput::new("plan")),
            Repeater::new("seats")
                .max_items_for_processing(|context: Context| async move {
                    Ok(
                        if context.state().get_string("plan").as_deref() == Some("pro") {
                            10
                        } else {
                            2
                        },
                    )
                })
                .schema([Component::from(TextInput::new("email"))])
                .into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// Texts that compare an amount with numbers.
fn amounts() -> Form {
    Form::new("amounts")
        .schema([
            Component::from(TextInput::new("amount")),
            Text::new("")
                .key("over")
                .content(when(
                    state("amount").is_greater_than(10000.0),
                    "over",
                    "not over",
                ))
                .into(),
            Text::new("")
                .key("under")
                .content(when(
                    state("amount").is_less_than(-10000.0),
                    "under",
                    "not under",
                ))
                .into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// The forms whose cases cover the limits and hidden values that keep the server safe.
fn security_forms() -> [Component; 4] {
    [
        concealed().into(),
        crowded().into(),
        busy().into(),
        secrets().into(),
    ]
}

/// Fields hidden in each way, a disabled one, and a field whose hook sets them all.
fn concealed() -> Form {
    recording(
        "concealed",
        vec![
            Component::from(TextInput::new("name").after_state_updated(
                |context: Context| async move {
                    for name in ["fixed", "closure", "inner", "shown", "locked"] {
                        context.set(name, "hooked");
                    }

                    Ok(())
                },
            )),
            TextInput::new("fixed").hidden(true).into(),
            TextInput::new("closure")
                .hidden(|_: Context| async { Ok(true) })
                .into(),
            Section::new("Hidden")
                .hidden(true)
                .schema([Component::from(TextInput::new("inner"))])
                .into(),
            TextInput::new("shown").hidden(value(true).is_true()).into(),
            TextInput::new("locked").disabled(true).into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({ "fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l" }))
    })
}

/// A form that holds at most 3 items, in a repeater that holds more by itself.
fn crowded() -> Form {
    Form::new("crowded")
        .max_items_for_processing(3)
        .schema([Repeater::new("members").schema([Component::from(TextInput::new("name"))])])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// A repeater whose items' field has a hook, and a text that counts the times it ran.
fn busy() -> Form {
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);

    Form::new("busy")
        .schema([
            Component::from(
                Repeater::new("entries")
                    .max_items_for_processing(200)
                    .schema([Component::from(TextInput::new("text").after_state_updated(
                        move |_: Context| {
                            counted.fetch_add(1, Ordering::SeqCst);
                            async { Ok(()) }
                        },
                    ))]),
            ),
            Text::new("")
                .key("runs")
                .content(move |_: Context| {
                    let runs = runs.load(Ordering::SeqCst);
                    async move { Ok(format!("{runs} hooks ran")) }
                })
                .into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// A field hidden by a fixed value, which an expression that hides a required field reads.
fn secrets() -> Form {
    recording(
        "secrets",
        vec![
            Component::from(TextInput::new("secret").hidden(true)),
            TextInput::new("code")
                .required(true)
                .hidden(state("secret").is_filled())
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "secret": "x" })) })
}

/// A repeater of teams, each with a repeater of members, whose hook reads its team's name
/// relative to the member. Their helper texts show their values, which a case can't name by
/// a new item's random key.
fn teams() -> Form {
    recording(
        "teams",
        vec![Component::from(
            Repeater::new("teams").schema([
                Component::from(
                    TextInput::new("name")
                        .required(true)
                        .helper_text(|context: Context| async move {
                            Ok(format!("Team {}", context.get_string("name").unwrap_or_default()))
                        }),
                ),
                Repeater::new("members")
                    .schema([
                        Component::from(
                            TextInput::new("who")
                                .required(true)
                                .helper_text(|context: Context| async move {
                                    Ok(format!("Member {}", context.get_string("who").unwrap_or_default()))
                                })
                                .after_state_updated(|context: Context| async move {
                                    let who = context.get_string("who").unwrap_or_default();
                                    let team = context.get_string("../../name").unwrap_or_default();
                                    context.set("copy", format!("{who}@{team}"));

                                    Ok(())
                                }),
                        ),
                        TextInput::new("copy").into(),
                    ])
                    .into(),
            ]),
        )],
    )
    .fill_using(|_| async {
        Ok(json!({ "teams": [
            { "name": "A", "members": [{ "who": "ada", "copy": "" }, { "who": "bob", "copy": "" }] },
            { "name": "B", "members": [] },
        ] }))
    })
}

/// The values `addresses()` submits, as nested objects and lists, which a flat map of state
/// paths doesn't decode into.
#[derive(Deserialize, Serialize)]
struct Addresses {
    address: Address,
    members: Vec<AddressMember>,
}

#[derive(Deserialize, Serialize)]
struct Address {
    city: Option<String>,
    lines: Vec<AddressLine>,
}

#[derive(Deserialize, Serialize)]
struct AddressLine {
    line: Option<String>,
}

#[derive(Deserialize, Serialize)]
struct AddressMember {
    name: Option<String>,
    meta: AddressMeta,
}

#[derive(Deserialize, Serialize)]
struct AddressMeta {
    role: Option<String>,
}

/// Sections with state paths around fields and repeaters, and inside a repeater's items. Its
/// text keyed `received` shows the values its submit handler last decoded, as JSON.
fn addresses() -> Form {
    let received = Arc::new(Mutex::new(None::<String>));
    let shown = Arc::clone(&received);

    Form::new("addresses")
        .fill_using(|_| async {
            Ok(json!({
                "address": { "city": "York", "lines": [{ "line": "1 Main St" }] },
                "members": [{ "name": "Ada", "meta": { "role": "admin" } }],
            }))
        })
        .schema([
            Component::from(
                Section::new("Address").state_path("address").schema([
                    Component::from(TextInput::new("city")),
                    Repeater::new("lines")
                        .schema([Component::from(TextInput::new("line"))])
                        .into(),
                ]),
            ),
            Repeater::new("members")
                .schema([
                    Component::from(TextInput::new("name")),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([Component::from(TextInput::new("role").required(true))])
                        .into(),
                ])
                .into(),
            Text::new("")
                .key("received")
                .content(move |_: Context| {
                    let values = shown.lock().expect("lock").clone();
                    async move { Ok(values.unwrap_or_else(|| "Nothing received".to_owned())) }
                })
                .into(),
        ])
        .submit_using(move |_, values: Addresses| {
            let json = serde_json::to_string(&values)
                .map_err(|error| laravel::Error::msg(error.to_string()));
            let received = Arc::clone(&received);
            async move {
                *received.lock().expect("lock") = Some(json?);
                Ok(())
            }
        })
}

/// Edge cases of fields, kept out of `form` so its cases don't depend on them.
fn edges() -> Form {
    Form::new("edges")
        .schema([
            Component::from(Repeater::new("bare").add_action_label("")),
            Repeater::new("members")
                .schema([Component::from(TextInput::new("name"))])
                .into(),
            TextInput::new("trigger")
                .after_state_updated(|context: Context| async move {
                    context.state().set("members", json!(["a", "b"]));
                    context.state().set("members.a.name", "Ada");

                    Ok(())
                })
                .into(),
            TextInput::new("watch")
                .after_state_updated(|context: Context| async move {
                    let kind = if context.old().is_string() {
                        "text"
                    } else {
                        "not text"
                    };
                    context.state().set("seen", kind);

                    Ok(())
                })
                .into(),
            TextInput::new("seen").into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// Settings that expressions work out from the form's state, in the browser and on the server.
fn expressions() -> Form {
    Form::new("expressions")
        .schema([
            Component::from(
                Select::new("contact_by").options([("email", "Email"), ("phone", "Phone")]),
            ),
            TextInput::new("contact")
                .label(when(
                    state("contact_by").is("phone"),
                    "Phone number",
                    "Email address",
                ))
                .input_type(switch(
                    state("contact_by"),
                    InputType::Email,
                    [case("phone", InputType::Tel)],
                ))
                .required(state("contact_by").is_filled())
                .into(),
            TextInput::new("company").into(),
            Section::new("Company")
                .key("company_details")
                .visible(state("company").is_filled())
                .schema([Component::from(TextInput::new("vat").required(true))])
                .into(),
            TextInput::new("age").into(),
            TextInput::new("guardian")
                .hidden(state("age").is_greater_than(17.0))
                .required(true)
                .into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("qty")),
                    TextInput::new("note")
                        .visible(state("qty").is_greater_than(0.0))
                        .required(true)
                        .into(),
                ])
                .into(),
            TextInput::new("lock").into(),
            Section::new("Locks")
                .key("locks")
                .disabled(state("lock").is("yes"))
                .schema([Component::from(
                    TextInput::new("locked_name").required(true),
                )])
                .into(),
            TextInput::new("probe").into(),
            Text::new(when(state("probe").is_in(["a", "b"]), "in", "out")).into(),
            Text::new(when(state("probe").is(1), "one", "not one")).into(),
            Text::new(when(
                any([
                    state("probe").is_less_than(-1.5),
                    all([
                        state("probe").is_filled(),
                        state("probe").is(state("company")),
                    ]),
                ]),
                "yes",
                "no",
            ))
            .into(),
            Text::new(when(state("rows").is_in(["k1"]), "has k1", "no k1")).into(),
            Text::new(when(state("probe").is_filled(), "filled", "blank")).into(),
        ])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// The page whose forms cover combinations of settings, one form for each case file in an area
/// that names it, kept apart from the `conformance` page so its cases don't shift those pages'
/// indexes.
fn combinations() -> Page {
    Page::new("combinations").title("Combinations").content([
        Component::from(values()),
        checks().into(),
        shapes().into(),
        branches().into(),
        paths().into(),
        containers().into(),
        defaults().into(),
        nested_submission().into(),
        liveness().into(),
        everything().into(),
        choices().into(),
        customs().into(),
        bubbling().into(),
    ])
}

/// Numeric and integer inputs with bounds and steps, filled with text and a number.
fn numbers() -> Form {
    recording(
        "numbers",
        vec![
            Component::from(
                TextInput::new("quantity")
                    .integer()
                    .min_value(1)
                    .max_value(100),
            ),
            TextInput::new("price")
                .numeric()
                .min_value(0)
                .step(0.01)
                .into(),
            TextInput::new("weight").numeric().into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "quantity": "3", "price": "19.90", "weight": 2 })) })
}

/// A form that accepts every submission.
fn accepting(key: &str, schema: Vec<Component>) -> Form {
    Form::new(key)
        .schema(schema)
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// A hook that appends `name` to the form's `log`.
fn log(name: &'static str) -> impl Fn(Context) -> std::future::Ready<laravel::Result<()>> + Clone {
    move |context: Context| {
        let logged = context.get_string("/log").unwrap_or_default();
        context.set("/log", format!("{logged}{name} "));
        std::future::ready(Ok(()))
    }
}

/// A field that holds any JSON value, unchanged.
#[derive(Clone, Debug)]
struct Bag {
    field: FieldBase,
}

filament::field_builders!(Bag);

impl Bag {
    fn new(name: &str) -> Self {
        Self {
            field: FieldBase::new("bag", name),
        }
    }
}

impl Field for Bag {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }
}

#[derive(Clone, Debug)]
struct EmptyList {
    field: FieldBase,
}

filament::field_builders!(EmptyList);

impl EmptyList {
    fn new(name: &str) -> Self {
        Self {
            field: FieldBase::new("emptyList", name),
        }
    }
}

impl Field for EmptyList {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn default_state<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async { Ok(json!(["fallback"])) })
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(if value.is_null() { json!([]) } else { value }) })
    }
}

/// A field that holds a whole number of stars, from 1 to 5.
#[derive(Clone, Debug)]
struct Stars {
    field: FieldBase,
}

filament::field_builders!(Stars);

impl Stars {
    fn new(name: &str) -> Self {
        Self {
            field: FieldBase::new("stars", name),
        }
    }
}

/// `value` as a whole number, however JSON holds it, such as `4.0`.
fn whole(value: &Value) -> Option<u64> {
    value.as_u64().or_else(|| {
        value
            .as_f64()
            .filter(|number| number.fract() == 0.0 && *number >= 0.0)
            .and_then(|number| format!("{number:.0}").parse().ok())
    })
}

impl Field for Stars {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new().insert("most", 5)) })
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(whole(&value).map_or(value, Value::from)) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(whole(&value).map_or(Value::Null, Value::from)) })
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() {
                return Ok(field.required_error(value));
            }

            Ok(match whole(value) {
                Some(1..=5) => None,
                _ => Some(format!(
                    "The {} field must be between 1 and 5 stars.",
                    field.validation_label()
                )),
            })
        })
    }
}

/// A field that holds items, each with the components of its schema.
#[derive(Clone, Debug)]
struct Checklist {
    field: FieldBase,
    schema: Prop<Schema>,
}

filament::field_builders!(Checklist);

impl Checklist {
    fn new(name: &str, schema: Vec<Component>) -> Self {
        Self {
            field: FieldBase::new("checklist", name),
            schema: Prop::fixed(schema.into()),
        }
    }
}

impl Field for Checklist {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.schema)
    }

    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Ok(Props::new().insert(
                "done",
                context.get_string("entry").as_deref() == Some("done"),
            ))
        })
    }
}

/// Values of every type filled into fields of each type.
fn values() -> Form {
    recording(
        "values",
        vec![
            Component::from(Select::new("empty_select").options([("a", "A")])),
            Select::new("null_select").options([("a", "A")]).into(),
            TextInput::new("empty_text").into(),
            TextInput::new("null_text").into(),
            TextInput::new("zero").into(),
            TextInput::new("negative").into(),
            TextInput::new("fraction").into(),
            TextInput::new("whole").into(),
            TextInput::new("digits").into(),
            Select::new("yes")
                .options([("true", "Yes"), ("false", "No")])
                .into(),
            TextInput::new("flag").into(),
            Select::new("repeated")
                .multiple(true)
                .options([("1", "One"), ("2", "Two")])
                .into(),
            Select::new("nothing")
                .multiple(true)
                .options([("1", "One")])
                .into(),
            Select::new("one")
                .multiple(true)
                .options([("x", "X")])
                .into(),
            Select::new("many").options([("a", "A"), ("b", "B")]).into(),
            Bag::new("bag").into(),
            Repeater::new("odd")
                .schema([Component::from(TextInput::new("label"))])
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "empty_select": "",
            "null_select": null,
            "empty_text": "",
            "null_text": null,
            "zero": 0,
            "negative": -1,
            "fraction": 1.5,
            "whole": 1000.0,
            "digits": "12345678901234567890",
            "yes": true,
            "flag": true,
            "repeated": [1, 1],
            "nothing": [],
            "one": "x",
            "many": ["a", "b"],
            "bag": { "nested": { "list": [1, "two"] } },
            "odd": {
                "": { "label": "blank" },
                "10": { "label": "ten" },
                "2": { "label": "two" },
                "a.b": { "label": "dotted" },
            },
        }))
    })
}

/// Fields whose own validation the browser's values meet or fail.
fn checks() -> Form {
    accepting(
        "checks",
        vec![
            Component::from(TextInput::new("text")),
            Select::new("pick").options([("1", "One")]).into(),
            Select::new("picks")
                .multiple(true)
                .options([("1", "One")])
                .into(),
            TextInput::new("short").max_length(3).into(),
            TextInput::new("needed").required(true).into(),
        ],
    )
}

/// A hook that sets values of every shape, and hooks inside a repeater's items that set values
/// relative to the item, or replace the repeater around them.
fn shapes() -> Form {
    recording(
        "shapes",
        vec![
            Component::from(TextInput::new("trigger").after_state_updated(
                |context: Context| async move {
                    context.set("count", 5);
                    context.set("tags", json!(["a"]));
                    context.set("cleared", Value::Null);
                    context.set("listed", json!([{ "name": "x" }]));
                    context.set("keyed", json!({ "k": { "name": "y" } }));
                    context.set("secret", "set");
                    context.set("locked", "set");

                    Ok(())
                },
            )),
            TextInput::new("count").into(),
            Select::new("tags")
                .multiple(true)
                .options([("a", "A")])
                .into(),
            Select::new("cleared")
                .multiple(true)
                .options([("a", "A")])
                .into(),
            Repeater::new("listed")
                .schema([Component::from(TextInput::new("name"))])
                .into(),
            Repeater::new("keyed")
                .schema([Component::from(TextInput::new("name"))])
                .into(),
            TextInput::new("secret")
                .hidden(|_: Context| async { Ok(true) })
                .into(),
            TextInput::new("locked").disabled(true).into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("qty").after_state_updated(
                        |context: Context| async move {
                            let qty = context.get_string("qty").unwrap_or_default();
                            context.set("meta.note", format!("{qty} ordered"));

                            Ok(())
                        },
                    )),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([Component::from(TextInput::new("note"))])
                        .into(),
                ])
                .into(),
            Repeater::new("list")
                .after_state_updated(log("list"))
                .schema([Component::from(
                    Section::new("Row").after_state_updated(log("row")).schema([
                        Component::from(TextInput::new("clear").after_state_updated(
                            |context: Context| async move {
                                context.set("../../list", json!([]));

                                Ok(())
                            },
                        )),
                        TextInput::new("replace")
                            .after_state_updated(|context: Context| async move {
                                context.set(
                                    "../../list",
                                    json!([{ "clear": "new", "replace": "new" }]),
                                );

                                Ok(())
                            })
                            .into(),
                    ]),
                )])
                .into(),
            TextInput::new("log").into(),
        ],
    )
}

/// `schema()` on a section with a state path inside a repeater's items, and on a keyed
/// section inside a section with a state path.
fn branches() -> Form {
    accepting(
        "branches",
        vec![
            Component::from(
                Repeater::new("items").schema([
                    Component::from(
                        Select::new("kind")
                            .options([("person", "Person"), ("company", "Company")])
                            .live(true),
                    ),
                    TextInput::new("summary").into(),
                    Section::new("Details")
                        .key("details")
                        .state_path("details")
                        .after_state_updated(|context: Context| async move {
                            context.set("summary", "Details changed");

                            Ok(())
                        })
                        .schema(|context: Context| async move {
                            Ok(
                                if context.get_string("kind").as_deref() == Some("company") {
                                    vec![Component::from(TextInput::new("company").default("Acme"))]
                                } else {
                                    vec![Component::from(
                                        TextInput::new("person").default("Ada").helper_text(
                                            |context: Context| async move {
                                                Ok(format!(
                                                    "Named {}",
                                                    context
                                                        .get_string("person")
                                                        .unwrap_or_default()
                                                ))
                                            },
                                        ),
                                    )]
                                },
                            )
                        })
                        .into(),
                ]),
            ),
            Section::new("Profile")
                .state_path("profile")
                .schema([
                    Component::from(TextInput::new("mode").live(true)),
                    Section::new("Extra")
                        .key("extra")
                        .schema(|context: Context| async move {
                            Ok(if context.get_string("mode").as_deref() == Some("long") {
                                vec![Component::from(TextInput::new("bio").default("A long bio"))]
                            } else {
                                vec![Component::from(TextInput::new("tagline").default("Short"))]
                            })
                        })
                        .into(),
                ])
                .into(),
        ],
    )
}

/// Live fields that render keys relative to keyed sections and repeater items, a field whose key
/// isn't its name, and components that a closure gives one key.
fn paths() -> Form {
    accepting(
        "paths",
        vec![
            Component::from(TextInput::new("title").live(true)),
            TextInput::new("dup").into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("note")),
                    Section::new("Box")
                        .key("box")
                        .schema([Component::from(
                            TextInput::new("a")
                                .live(true)
                                .partially_render_components_after_state_updated([
                                    "../note", "/title",
                                ]),
                        )])
                        .into(),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([Component::from(
                            TextInput::new("b")
                                .live(true)
                                .partially_render_components_after_state_updated(["note"]),
                        )])
                        .into(),
                ])
                .into(),
            Select::new("owner")
                .key("finder")
                .live(true)
                .partially_render_after_state_updated(true)
                .get_search_results_using(|context: Context, search: String| async move {
                    let title = context.get_string("title").unwrap_or_default();

                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} for {title}"),
                    )])
                })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("Owner {value}")))
                        .collect())
                })
                .into(),
            Section::new("Twins")
                .schema(|context: Context| async move {
                    Ok(if context.get_string("dup").as_deref() == Some("yes") {
                        vec![TextInput::new("twin").into(), TextInput::new("twin").into()]
                    } else {
                        vec![TextInput::new("twin").into()]
                    })
                })
                .into(),
        ],
    )
}

/// Repeaters inside keyed sections with state paths, inside items with sections and repeaters
/// of their own, and inside disabled and hidden sections, and a custom component inside an item.
fn containers() -> Form {
    accepting(
        "containers",
        vec![
            Component::from(
                Section::new("Team")
                    .key("team")
                    .state_path("team")
                    .schema([Repeater::new("members").schema([TextInput::new("name")])]),
            ),
            Repeater::new("groups")
                .schema([
                    Component::from(TextInput::new("title")),
                    Section::new("Info")
                        .state_path("info")
                        .schema([TextInput::new("note")])
                        .into(),
                    Repeater::new("subs").schema([TextInput::new("x")]).into(),
                    CustomComponent::new("filler", json!({}))
                        .key("filler")
                        .write_method("fill", |context: Context, _: IgnoredAny| async move {
                            context.set("title", "Filled");
                            context.set("info.note", "Noted");

                            Ok(())
                        })
                        .into(),
                ])
                .into(),
            Section::new("Frozen")
                .key("frozen")
                .disabled(true)
                .schema([Repeater::new("frozen_list").schema([TextInput::new("x")])])
                .into(),
            Section::new("Gone")
                .key("gone")
                .hidden(true)
                .schema([Repeater::new("gone_list").schema([TextInput::new("x")])])
                .into(),
        ],
    )
}

/// Defaults that read the fields beside them in a repeater's item, in a disabled field and in a
/// field that a closure hides, and a select's default with a fill of `null` or none.
fn defaults() -> Form {
    accepting(
        "defaults",
        vec![
            Component::from(Select::new("picked").options([("a", "A")]).default("a")),
            Select::new("unpicked")
                .options([("a", "A")])
                .default("a")
                .into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("base").default("b")),
                    TextInput::new("derived")
                        .default(|context: Context| async move {
                            Ok(format!(
                                "{}!",
                                context.get_string("base").unwrap_or_default()
                            ))
                        })
                        .into(),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([
                            TextInput::new("inner").default(|context: Context| async move {
                                Ok(format!(
                                    "{}?",
                                    context.get_string("../base").unwrap_or_default()
                                ))
                            }),
                        ])
                        .into(),
                    TextInput::new("locked").disabled(true).default("L").into(),
                    TextInput::new("secret")
                        .hidden(|_: Context| async { Ok(true) })
                        .default("S")
                        .into(),
                ])
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "picked": null, "rows": [{ "base": "x" }] })) })
}

/// Fields inside a repeater's items that leave or change what they submit.
fn nested_submission() -> Form {
    recording(
        "nested_submission",
        vec![
            Component::from(TextInput::new("show").max_length(3)),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("code")),
                    TextInput::new("name")
                        .submit_using(|context: Context, value: Value| async move {
                            let code = context.get_string("code").unwrap_or_default();

                            Ok(Value::from(format!(
                                "{}/{code}",
                                value.as_str().unwrap_or_default()
                            )))
                        })
                        .into(),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([
                            Component::from(TextInput::new("note").submitted(false)),
                            TextInput::new("kept").into(),
                        ])
                        .into(),
                    Repeater::new("drafts")
                        .submitted(false)
                        .schema([TextInput::new("d")])
                        .into(),
                    TextInput::new("locked")
                        .disabled(true)
                        .submitted_when_disabled(|context: Context| async move {
                            Ok(context.get_string("code").as_deref() == Some("keep"))
                        })
                        .submit_using(|_, value: Value| async move {
                            Ok(Value::from(
                                value.as_str().unwrap_or_default().to_uppercase(),
                            ))
                        })
                        .into(),
                ])
                .into(),
            Repeater::new("extras")
                .hidden(state("show").is_blank())
                .submitted_when_hidden(true)
                .schema([TextInput::new("e")])
                .into(),
            Repeater::new("teams")
                .hidden(true)
                .submitted_when_hidden(true)
                .schema(|_| async {
                    Ok(vec![
                        Component::from(TextInput::new("name")),
                        TextInput::new("role")
                            .default("Member")
                            .submitted(false)
                            .into(),
                        Repeater::new("members")
                            .schema(|_| async { Ok(vec![Component::from(TextInput::new("name"))]) })
                            .into(),
                    ])
                })
                .into(),
            TextEntry::new("preview")
                .state(|context: Context| async move { Ok(context.get("note")) })
                .into(),
            TextInput::new("note")
                .default("Draft")
                .visible(
                    |context: Context| async move { Ok(context.get("teams.0.role") == "Member") },
                )
                .into(),
            Repeater::new("tags")
                .submit_using(|_, value: Value| async move {
                    Ok(Value::from(match value {
                        Value::Array(items) => format!("{} items", items.len()),
                        other => format!("not a list: {other}"),
                    }))
                })
                .schema([TextInput::new("t")])
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "rows": [{ "code": "keep", "locked": "first" }, { "code": "drop", "locked": "second" }],
            "teams": [{ "name": "Engineering", "members": [{ "name": "Ada" }] }]
        }))
    })
}

/// Live fields that are disabled or hidden in each way, and the forms of `live()`.
fn liveness() -> Form {
    let note = |name: &'static str| {
        move |context: Context| {
            context.set("log", name);
            std::future::ready(Ok(()))
        }
    };

    accepting(
        "liveness",
        vec![
            Component::from(TextInput::new("lock")),
            TextInput::new("hide").into(),
            TextInput::new("log").into(),
            TextInput::new("fixed_off").live(true).disabled(true).into(),
            TextInput::new("expr_off")
                .live(true)
                .disabled(state("lock").is_filled())
                .into(),
            TextInput::new("called")
                .live_on_blur(|_: Context| async { Ok(true) })
                .into(),
            TextInput::new("both")
                .live_on_blur(true)
                .live_debounce(Duration::from_millis(500))
                .into(),
            TextInput::new("zero").live_debounce(Duration::ZERO).into(),
            TextInput::new("shown")
                .live(true)
                .hidden(state("hide").is_filled())
                .after_state_updated(note("shown"))
                .into(),
            TextInput::new("concealed")
                .live(true)
                .hidden(|_: Context| async { Ok(true) })
                .after_state_updated(note("concealed"))
                .into(),
            Section::new("Locks")
                .key("locks")
                .disabled(state("lock").is_filled())
                .schema([TextInput::new("inside").live(true)])
                .into(),
            TextInput::new("reset")
                .live_on_blur(true)
                .live_debounce(Duration::from_millis(500))
                .live(true)
                .into(),
            TextInput::new("blur_then_debounce")
                .live_on_blur(true)
                .live(true)
                .live_debounce(Duration::from_millis(750))
                .into(),
            TextInput::new("debounce_then_blur")
                .live_debounce(Duration::from_millis(750))
                .live(true)
                .live_on_blur(true)
                .into(),
            TextInput::new("disabled")
                .live_on_blur(true)
                .live(false)
                .into(),
            TextInput::new("reenabled")
                .live(false)
                .live_on_blur(true)
                .into(),
            TextInput::new("callback_replaced")
                .live(|_: Context| async {
                    Err::<bool, _>(laravel::Error::msg("replaced live callback"))
                })
                .live(true)
                .live_debounce(Duration::from_millis(250))
                .into(),
            TextInput::new("dynamic")
                .live(|context: Context| async move {
                    Ok(context.get_string("lock").as_deref() != Some("yes"))
                })
                .live_on_blur(true)
                .live_debounce(|_: Context| async { Ok(Duration::from_millis(350)) })
                .into(),
            TextInput::new("minimum")
                .live_debounce(Duration::from_millis(1))
                .into(),
        ],
    )
}

/// Every setting that takes an expression, following `mode`.
fn everything() -> Form {
    let on = || state("mode").is("on");

    recording(
        "everything",
        vec![
            Component::from(TextInput::new("mode")),
            TextInput::new("text")
                .helper_text(when(on(), "Help on", "Help off"))
                .placeholder(when(on(), "Place on", ""))
                .prefix(when(on(), "pre", ""))
                .suffix(when(on(), "suf", ""))
                .max_length(when(on(), 2_usize, 0))
                .datalist(when(on(), vec!["On".to_owned()], vec!["Off".to_owned()]))
                .revealable(when(on(), true, false))
                .into(),
            Select::new("pick")
                .options(when(
                    on(),
                    vec![SelectOption::new("on", "On")],
                    vec![SelectOption::new("off", "Off")],
                ))
                .into(),
            Select::new("flex")
                .options([("a", "A")])
                .multiple(when(on(), true, false))
                .searchable(when(on(), true, false))
                .into(),
            Repeater::new("rows")
                .add_action_label(when(on(), "Add row", ""))
                .schema([Text::new(when(
                    state("../../mode").is("on"),
                    "Row on",
                    "Row off",
                ))])
                .into(),
            Section::new("Head")
                .key("head")
                .heading(when(on(), "On", "Off"))
                .description(when(on(), "Described", ""))
                .into(),
            TextInput::new("quiet").submitted(on()).into(),
            TextInput::new("ghost")
                .hidden(on())
                .submitted_when_hidden(on())
                .into(),
            TextInput::new("own")
                .live(true)
                .partially_render_after_state_updated(on())
                .into(),
            TextInput::new("seen").visible(on()).required(true).into(),
        ],
    )
}

/// Selects whose options follow a live field in a repeater's item, change with the state, or
/// repeat a value, and selects that search the server.
fn choices() -> Form {
    let labels = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&labels);

    accepting(
        "choices",
        vec![
            Component::from(TextInput::new("tier")),
            Select::new("plan")
                .options(|context: Context| async move {
                    let basic = context.get_string("tier").as_deref() == Some("basic");

                    Ok(vec![
                        SelectOption::new("free", "Free"),
                        SelectOption::new("pro", "Pro").disabled(basic),
                    ])
                })
                .into(),
            Select::new("dup")
                .options([
                    SelectOption::new("a", "First").disabled(true),
                    SelectOption::new("a", "Second"),
                    SelectOption::new("a", "Third"),
                ])
                .into(),
            Repeater::new("orders")
                .schema([
                    Component::from(
                        Select::new("country")
                            .options([("fr", "France"), ("gb", "United Kingdom")])
                            .live(true),
                    ),
                    Select::new("city")
                        .options(|context: Context| async move {
                            Ok(match context.get_string("country").as_deref() {
                                Some("fr") => vec![SelectOption::new("paris", "Paris")],
                                Some("gb") => vec![SelectOption::new("london", "London")],
                                _ => Vec::new(),
                            })
                        })
                        .into(),
                    Select::new("owner")
                        .get_search_results_using(|context: Context, search: String| async move {
                            let country = context
                                .get_string("country")
                                .unwrap_or_else(|| "-".to_owned());

                            Ok(vec![SelectOption::new(
                                "1",
                                format!("{search} in {country}"),
                            )])
                        })
                        .get_option_labels_using(|_, values: Vec<String>| async move {
                            Ok(values
                                .into_iter()
                                .map(|value| {
                                    SelectOption::new(value.clone(), format!("Owner {value}"))
                                })
                                .collect())
                        })
                        .into(),
                ])
                .into(),
            Select::new("people")
                .multiple(true)
                .get_search_results_using(|_, _: String| async { Ok(Vec::new()) })
                .get_option_labels_using(move |_, values: Vec<String>| {
                    let call = counted.fetch_add(1, Ordering::SeqCst) + 1;
                    async move {
                        Ok(values
                            .into_iter()
                            .map(|value| {
                                SelectOption::new(
                                    value.clone(),
                                    format!("Person {value}, call {call}"),
                                )
                            })
                            .collect())
                    }
                })
                .into(),
            Text::new("")
                .key("labels")
                .content(move |_: Context| {
                    let labels = labels.load(Ordering::SeqCst);
                    async move { Ok(format!("{labels} labels")) }
                })
                .into(),
        ],
    )
}

/// Custom fields, a custom field with items, and custom components with a key, a state path,
/// components from `schema()`, and hidden by a closure.
fn customs() -> Form {
    recording(
        "customs",
        vec![
            Component::from(
                Stars::new("score")
                    .required(true)
                    .label("Score")
                    .live_on_blur(true)
                    .after_state_updated(|context: Context| async move {
                        context.set(
                            "summary",
                            format!("{} to {}", context.old(), context.get("score")),
                        );

                        Ok(())
                    }),
            ),
            TextInput::new("summary").into(),
            Checklist::new("checks", vec![Component::from(TextInput::new("entry"))])
                .max_items_for_processing(2)
                .into(),
            Repeater::new("rows").schema([Bag::new("bag")]).into(),
            CustomComponent::new("card", json!({}))
                .key("card")
                .state_path("card")
                .schema(|_| async { Ok(vec![TextInput::new("title").default("Untitled").into()]) })
                .into(),
            CustomComponent::new("cloak", json!({}))
                .key("cloak")
                .hidden(|_: Context| async { Ok(true) })
                .method("ping", |_: Context, _: IgnoredAny| async { Ok("pong") })
                .into(),
        ],
    )
}

/// Hooks around fields, inside a repeater's items and around a repeater in a custom component,
/// each of which appends its name to `log`.
fn bubbling() -> Form {
    accepting(
        "bubbling",
        vec![
            Component::from(TextInput::new("log")),
            Section::new("Outer")
                .after_state_updated(log("outer"))
                .schema([
                    Component::from(
                        Section::new("Inner")
                            .after_state_updated(log("inner"))
                            .schema([
                                Component::from(TextInput::new("a").after_state_updated(log("a"))),
                                TextInput::new("b").after_state_updated(log("b")).into(),
                            ]),
                    ),
                    Repeater::new("rows")
                        .partially_render_components_after_state_updated(["/log"])
                        .after_state_updated(log("rows"))
                        .schema(
                            [Section::new("Row").after_state_updated(log("row")).schema([
                                TextInput::new("x")
                                    .required(true)
                                    .after_state_updated(log("x")),
                            ])],
                        )
                        .into(),
                ])
                .into(),
            CustomComponent::new("wrap", json!({}))
                .key("wrap")
                .after_state_updated(log("wrap"))
                .schema([Repeater::new("list")
                    .after_state_updated(log("list"))
                    .schema([TextInput::new("y")])])
                .into(),
        ],
    )
}

/// The second fixture panel, whose pages sort, group and hide their navigation items.
fn navigation() -> Panel {
    Panel::new("navigation")
        .brand_name("Acme")
        .navigation_groups([
            NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth),
            NavigationGroup::new("Content"),
        ])
        .pages([
            Page::new("site-settings")
                .navigation_group("Settings")
                .navigation_icon("heroicon-o-cog-6-tooth")
                .active_navigation_icon("heroicon-s-cog-6-tooth"),
            Page::new("billing")
                .navigation_group("Settings")
                .navigation_sort(-2),
            Page::new("reports")
                .navigation_label("All reports")
                .navigation_icon(Heroicon::ChartBar)
                .navigation_sort(2),
            Page::new("audit").register_navigation(false),
            Page::new("overview")
                .title("Overview")
                .heading("Welcome back")
                .subheading("Here is what changed.")
                .navigation_sort(1),
            Page::new("help").subheading("").navigation_icon(""),
            Page::new("archive")
                .navigation_group("Archive")
                .navigation_sort(-5),
            Page::new("posts").navigation_group("Content"),
        ])
}

#[laravel::test]
async fn every_conformance_case_passes() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../conformance");
    let schema: Value = serde_json::from_str(
        &fs::read_to_string(root.join("contract.schema.json")).expect("schema"),
    )
    .expect("the schema is JSON");
    let mut cases = Vec::new();
    collect(&root.join("cases"), &mut cases);
    cases.sort();
    assert!(!cases.is_empty(), "no conformance cases");

    let mut failures = String::new();

    for path in cases {
        let name = path
            .strip_prefix(&root)
            .unwrap_or(&path)
            .display()
            .to_string();
        let mut case: Value = serde_json::from_str(&fs::read_to_string(&path).expect("case"))
            .expect("the case is JSON");
        let app = common::app([fixture(), navigation()]);
        let steps = case["steps"].as_array_mut().expect("steps");
        if steps
            .iter()
            .any(|step| step["request"].get("file").is_some())
        {
            app.scope(async || storage::fake("local"))
                .await
                .expect("fake upload disk");
        }

        let mut uploaded: Option<Value> = None;
        for (index, step) in steps.iter_mut().enumerate() {
            let mut want = expected(&step["response"]);
            for message in [&mut step["request"], &mut want] {
                if message["json"]["reference"] == "$upload" {
                    message["json"]["reference"] = uploaded.clone().expect("previous upload");
                }
            }
            if step["request"]["json"]["state"]["cover"] == "$upload" {
                step["request"]["json"]["state"]["cover"] =
                    uploaded.clone().expect("previous upload");
            }
            let response = send(&app, &step["request"]).await;
            let problems = check(&step["request"], &want, &response, &schema);

            if !problems.is_empty() {
                let _ = writeln!(
                    failures,
                    "{name}, step {}:\n  {}",
                    index + 1,
                    problems.join("\n  ")
                );
                break;
            }
            if step["request"].get("file").is_some() && want["status"] == 201 {
                let body: Value = serde_json::from_str(&response.text()).expect("upload JSON");
                let reference = &body["reference"];
                assert!(reference.as_str().expect("reference").starts_with("tmp:"));
                uploaded = Some(reference.clone());
            }
        }
    }

    assert!(failures.is_empty(), "conformance cases failed:\n{failures}");
}

fn collect(directory: &Path, cases: &mut Vec<PathBuf>) {
    for entry in fs::read_dir(directory).expect("cases directory") {
        let path = entry.expect("entry").path();

        if path.is_dir() {
            collect(&path, cases);
        } else if path
            .extension()
            .is_some_and(|extension| extension == "json")
        {
            cases.push(path);
        }
    }
}

/// The response this language should give: its own when the case accepts a difference.
fn expected(response: &Value) -> Value {
    response
        .get("rust")
        .cloned()
        .unwrap_or_else(|| response.clone())
}

async fn send(app: &Application, request: &Value) -> TestResponse {
    let path = request["path"].as_str().expect("path");
    let mut pending = match request["method"].as_str().unwrap_or("GET") {
        "GET" => app.get(path),
        "POST" => app.post(path),
        method => panic!("the runner doesn't send {method}"),
    }
    .header("Accept", "application/json");

    if let Some(json) = request.get("json") {
        pending = pending.json(json);
    } else if let Some(file) = request.get("file") {
        if let Some(fields) = request.get("fields") {
            pending = pending.form(fields);
        }
        let bytes: Vec<u8> = serde_json::from_value(file["bytes"].clone()).expect("file bytes");
        pending = pending.attach(
            "file",
            Attachment::from_data(bytes, file["name"].as_str().expect("file name"))
                .mime(file["type"].as_str().expect("file type")),
        );
    } else if let Some(body) = request.get("body") {
        pending = pending.body(body.as_str().expect("a raw body is text").to_owned());
    }

    // After the body, since `json()` sets `Content-Type` and `Accept`, and the case's own win.
    for (name, value) in request
        .get("headers")
        .and_then(Value::as_object)
        .into_iter()
        .flatten()
    {
        pending = pending.header(name, value.as_str().expect("header values are text"));
    }

    pending.await
}

/// What's wrong with `response`, which should match `expected` and the contract.
fn check(
    request: &Value,
    expected: &Value,
    response: &TestResponse,
    schema: &Value,
) -> Vec<String> {
    let mut problems = Vec::new();
    let status = response.status().as_u16();

    if expected["status"].as_u64() != Some(u64::from(status)) {
        problems.push(format!(
            "status {status}, expected {}: {}",
            expected["status"],
            response.text()
        ));

        return problems;
    }

    let want = expected.get("json");
    let upload = matches!(status, 200 | 201)
        && request["headers"].as_object().is_some_and(|headers| {
            headers
                .keys()
                .any(|name| name.eq_ignore_ascii_case("X-Filament-Upload"))
        });

    if want.is_none() && status != 200 && !upload {
        return problems;
    }

    let Ok(body) = serde_json::from_str::<Value>(&response.text()) else {
        problems.push(format!("the body isn't JSON: {}", response.text()));

        return problems;
    };

    if let Some(want) = want {
        matches(want, &body, "$", &mut problems);
    }

    if upload {
        conforms(schema, "UploadFile", &body, "$", &mut problems);
    } else if status == 200 {
        if request["method"] == "POST" {
            conforms(schema, "MethodResponse", &body, "$", &mut problems);
        }

        if request["headers"].get("X-Inertia").is_some() {
            conforms(
                schema,
                "Panel",
                &body["props"]["panel"],
                "$.props.panel",
                &mut problems,
            );
            conforms(
                schema,
                "Page",
                &body["props"]["page"],
                "$.props.page",
                &mut problems,
            );
        }
    }

    problems
}

/// Compares `actual` with `want`, where `"$any"` matches any value and an object with
/// `"$etc": true` allows keys it doesn't name.
fn matches(want: &Value, actual: &Value, at: &str, problems: &mut Vec<String>) {
    match (want, actual) {
        (Value::String(any), _) if any == "$any" => {}
        (Value::Object(want), Value::Object(actual)) => {
            let etc = want.get("$etc") == Some(&Value::Bool(true));

            for (key, value) in want.iter().filter(|(key, _)| *key != "$etc") {
                match actual.get(key) {
                    Some(actual) => matches(value, actual, &format!("{at}.{key}"), problems),
                    None => problems.push(format!("{at}.{key} is missing")),
                }
            }

            if !etc {
                for key in actual.keys().filter(|key| !want.contains_key(*key)) {
                    problems.push(format!("{at}.{key} is unexpected: {}", actual[key]));
                }
            }
        }
        (Value::Array(want), Value::Array(actual)) if want.len() == actual.len() => {
            for (index, (want, actual)) in want.iter().zip(actual).enumerate() {
                matches(want, actual, &format!("{at}[{index}]"), problems);
            }
        }
        (Value::Number(want), Value::Number(actual)) if want.as_f64() == actual.as_f64() => {}
        _ if want == actual => {}
        _ => problems.push(format!("{at} is {actual}, expected {want}")),
    }
}

/// Checks `value` against the contract's type `name`.
fn conforms(schema: &Value, name: &str, value: &Value, at: &str, problems: &mut Vec<String>) {
    let mut root: Map<String, Value> = schema.as_object().expect("the schema is an object").clone();
    root.insert(
        "$ref".to_owned(),
        Value::String(format!("#/definitions/{name}")),
    );
    let validator = jsonschema::validator_for(&Value::Object(root)).expect("the schema compiles");

    for error in validator.iter_errors(value) {
        problems.push(format!(
            "{at}{} doesn't fit {name}: {error}",
            error.instance_path()
        ));
    }
}
