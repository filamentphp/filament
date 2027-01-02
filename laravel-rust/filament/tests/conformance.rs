//! The shared conformance cases in `conformance/cases/`, which Laravel PHP and Laravel Go run too,
//! against the fixture panel that `conformance/README.md` describes.

#[path = "conformance/actions.rs"]
mod actions;
#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
#[path = "conformance/charts.rs"]
mod charts;
mod common;
#[path = "conformance/entries.rs"]
mod entries;
#[path = "conformance/fieldsets.rs"]
mod fieldsets;
#[path = "conformance/fill_callbacks.rs"]
mod fill_callbacks;
#[path = "conformance/history.rs"]
mod history;
#[path = "conformance/member_roles.rs"]
mod member_roles;
#[path = "conformance/nested_resources.rs"]
mod nested_resources;
#[path = "conformance/page_filters.rs"]
mod page_filters;
#[path = "conformance/persistence.rs"]
mod persistence;
#[path = "conformance/section_slots.rs"]
mod section_slots;
#[path = "conformance/select_defaults.rs"]
mod select_defaults;
#[path = "conformance/stats.rs"]
mod stats;
#[path = "conformance/subjects.rs"]
mod subjects;
#[path = "conformance/tables.rs"]
mod tables;
#[path = "conformance/tabs.rs"]
mod tabs;
#[path = "conformance/timeline.rs"]
mod timeline;
#[path = "common/user.rs"]
mod user;
#[path = "conformance/wizard.rs"]
mod wizard;

use std::collections::BTreeMap;
use std::fmt::Write as _;
use std::fs;
use std::future;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::actions::{Action, ActionGroup};
use filament::auth::AppAuthentication;
use filament::collaboration::Discussion;
use filament::expression::{all, any, case, state, switch, value, when};
use filament::forms::builder::Block;
use filament::forms::{
    BoxFuture, Builder, Checkbox, CheckboxList, ColorPicker, ColorPickerPreset, DatePicker,
    DateRangePicker, DateRangePreset, DateTimePicker, Field, FieldBase, FileUpload,
    FileUploadPanelLayout, Form, Hidden, InputType, KeyValue, Mask, MentionProvider, Radio,
    Repeater, ResolvedField, RichContent, RichContentCustomBlock, RichEditor, RichEditorTool,
    Select, SelectOption, SelectOptionPage, SelectOptions, TagsInput, TextColor, TextInput,
    Textarea, TimePicker, Toggle, ToggleButtons, ToolbarButtonGroup,
};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::navigation::{NavigationGroup, NavigationItem};
use filament::props::{Prop, Props};
use filament::resources::Resource;
use filament::schemas::{
    Breakpoint, Button, Callout, Center, CollaborationCenter, Component, CustomComponent,
    EmptyState, Flex, Grid, Group, HeadingLevel, Icon, Image, Inbox, InboxItem, Method, Modal,
    Responsive, Section, Span, TableColumn, Text, Timeline, UnorderedList,
};
use filament::tables::TextColumn;
use filament::{
    Alignment, Breadcrumb, Color, Context, FontFamily, FontWeight, GridDirection, HasLabel,
    Heroicon, HtmlString, IconPosition, IconSize, Page, Panel, Plugin, Realtime, Schema, Size,
    Subject, TextSize, Upload, Width,
};
use laravel::Enum as _;
use laravel::OrAbort;
use laravel::auth::Access;
use laravel::http::client::Attachment;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::model;
use laravel::storage;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::validation::{Field as RuleField, InvalidInput, Rule, RuleError, ValidationRule};
use laravel_core::html::escape;
use serde::de::IgnoredAny;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use tables::ShippingStatus;
use user::User;

#[model]
#[derive(Default)]
struct Post {
    id: u64,
}

/// The `admin` panel's viewer of its `posts` list, which `X-Hide-Posts` hides.
#[derive(Clone)]
struct Reader {
    posts: bool,
}

#[middleware]
async fn reader(mut request: Request, next: Next) -> laravel::Result<Response> {
    let posts = request.header("X-Hide-Posts").is_none();
    request.extensions_mut().insert(Reader { posts });
    Ok(next.run(request).await)
}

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
        .schema((
            Section::new("Profile")
                .description("Who you are")
                .schema(|_| async {
                    Err::<Vec<Component>, _>(laravel::Error::msg(
                        "the replaced schema callback ran",
                    ))
                })
                .schema((
                    TextInput::new("name")
                        .required(true)
                        .max_length(10)
                        .placeholder("Your name"),
                    TextInput::new("email").email(),
                )),
            Select::new("country").required(true).options([
                SelectOption::new("fr", "France"),
                SelectOption::new("us", "United States"),
                SelectOption::new("de", "Germany").disabled(true),
            ]),
            Select::new("tags")
                .multiple(true)
                .options([("a", "A"), ("b", "B")]),
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    let Some(search) = search else {
                        return Ok(Vec::new());
                    };
                    let country = context
                        .state()
                        .get_string("country")
                        .unwrap_or_else(|| "-".to_owned());

                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} in {country}"),
                    )])
                }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                }),
            Select::new("reviewers")
                .multiple(true)
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                }),
            Select::new("secret")
                .hidden(true)
                .searchable(true)
                .options(SelectOptions::remote(|_, search| async move {
                    Ok(search
                        .map(|_| SelectOption::new("1", "One"))
                        .into_iter()
                        .collect())
                }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), value))
                        .collect())
                }),
            TextInput::new("city")
                .live(true)
                .after_state_updated(|context: Context| async move {
                    let city = context.state().get_string("city").unwrap_or_default();
                    context.state().set("summary", format!("Lives in {city}"));

                    Ok(())
                }),
            TextInput::new("summary"),
            Repeater::new("members")
                .default_items(0)
                .cloneable(true)
                .schema([TextInput::new("name").required(true)]),
            Section::new("Locked")
                .key("locked")
                .disabled(true)
                .schema([Repeater::new("archived")
                    .default_items(0)
                    .schema([TextInput::new("name")])]),
        ))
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

    let countries = tables::countries();
    let source_table = Page::new("source-table").content([countries.get_table()]);
    let posts = Resource::<_, Reader>::new(Post::query)
        .authorize_resource_using(|viewer: &Reader| viewer.posts)
        .table(|table| table.columns([TextColumn::new(Post::id)]));

    let panel = Panel::new("admin")
        .middleware(reader)
        .realtime_navigation_badges(["posts"])
        .resources([countries])
        .resources([posts]);

    panel.pages(vec![
        Page::new("conformance").title("Conformance").content(
            [
                Component::from(Text::new("Fill in the form.")),
                form.into(),
                edges.into(),
                expressions.into(),
            ]
            .into_iter()
            .chain(area_forms())
            .collect::<Vec<_>>(),
        ),
        combinations(),
        schema_layout(),
        grid(),
        schema_images(),
        flex_layout(),
        dynamic_items(),
        section_slots::page(),
        section_slots::labels(),
        section_slots::save(),
        charts::page(),
        stats::page(),
        page_filters::page(),
        fieldsets::page(),
        tabs::page(),
        wizard::page(),
        actions::page(),
        actions::notification_buttons(),
        actions::notifications(),
        actions::outcomes(),
        Page::new("inbox").content([Inbox::new().sources([
            Prop::from(|_| async {
                Ok(vec![
                    InboxItem::new("call-42")
                        .title("Call Acme")
                        .assigned_to_group("7", "Sales", true)
                        .actions([Action::new("complete")
                            .action(Method::write(|_, _: IgnoredAny| async { Ok(42) }))]),
                ])
            }),
            Prop::from(|_| async {
                Ok(vec![
                    InboxItem::new("visit-3")
                        .title("Visit North")
                        .assigned_to("7", "Sam", false),
                    InboxItem::new("visit-4").title("Visit South"),
                ])
            }),
        ])]),
        entries::page(),
        entries::text(),
        entries::dates(),
        entries::icon(),
        entries::color(),
        entries::image(),
        entries::repeatable(),
        entries::key_value(),
        entries::lazy(),
        key_value(),
        tags_input(),
        builder(),
        date_time_picker(),
        form_settings(),
        subjects::page(),
        checkout(),
        Page::new("hidden-fields").content([recording(
            "form",
            vec![
                Hidden::new("source")
                    .default("  web  ")
                    .required(true)
                    .rules([Rule::min_length(3)])
                    .fill_using(|_, value: Value| async move {
                        Ok(json!(
                            value.as_str().unwrap_or_default().trim().to_uppercase()
                        ))
                    })
                    .submit_using(|_, value: Value| async move {
                        Ok(json!(value.as_str().unwrap_or_default().to_lowercase()))
                    })
                    .live(true)
                    .after_state_updated(|context: Context| async move {
                        context.set(
                            "seen",
                            format!(
                                "{}:{}",
                                context.old().as_str().unwrap_or_default(),
                                context.get_string("source").unwrap_or_default()
                            ),
                        );
                        Ok(())
                    })
                    .into(),
                Hidden::new("seen").default("").into(),
                TextInput::new("private")
                    .hidden(true)
                    .default("server-only")
                    .into(),
                Section::new("Metadata")
                    .state_path("meta")
                    .schema([Hidden::new("code").default("draft").required(true)])
                    .into(),
                Repeater::new("rows")
                    .default_items(0)
                    .schema([Hidden::new("code")
                        .default("fallback")
                        .required(true)
                        .fill_using(|_, value: Value| async move {
                            Ok(json!(
                                value.as_str().unwrap_or_default().trim().to_uppercase()
                            ))
                        })
                        .submit_using(|_, value: Value| async move {
                            Ok(json!(value.as_str().unwrap_or_default().to_lowercase()))
                        })])
                    .into(),
            ],
        )
        .fill_using(|_| async { Ok(json!({"rows": [{"code": "  row  "}]})) })]),
        Page::new("lazy-loading").content((
            Text::new("Revenue")
                .key("total")
                .lazy_loaded(true)
                .poll(Duration::from_secs(10)),
            Text::new("Static")
                .key("static")
                .lazy_loaded(true)
                .lazy_loaded(false),
            recording(
                "editor",
                vec![
                    TextInput::new("period")
                        .default("month")
                        .after_state_updated(|context: Context| async move {
                            context.set("period", "hook-ran");
                            Ok(())
                        })
                        .into(),
                    Section::new("Details")
                        .key("details")
                        .schema(
                            Schema::new((
                                TextInput::new("name").default("Draft").required(true),
                                Text::new(|context: Context| async move {
                                    Ok(context.get_string("period").unwrap_or_default())
                                }),
                                Text::new("Nested").key("nested").lazy_loaded(true),
                            ))
                            .lazy_loaded(true),
                        )
                        .into(),
                ],
            ),
        )),
        Page::new("polling").content((
            Text::new("Revenue")
                .key("total")
                .poll(Duration::from_secs(10)),
            Text::new("Static")
                .key("static")
                .poll(Duration::from_secs(60))
                .without_polling(),
            recording(
                "filters",
                vec![
                    TextInput::new("period")
                        .default("month")
                        .after_state_updated(|context: Context| async move {
                            context.set("period", "hook-ran");
                            Ok(())
                        })
                        .into(),
                    Text::new(|context: Context| async move {
                        Ok(context.get_string("period").unwrap_or_default())
                    })
                    .key("amount")
                    .poll(|context: Context| async move {
                        Ok(match context.get_string("period").as_deref() {
                            Some("stopped") => None,
                            Some("year") => Some(Duration::from_secs(30)),
                            _ => Some(Duration::from_secs(5)),
                        })
                    })
                    .hidden(|context: Context| async move {
                        Ok(context.get_string("period").as_deref() == Some("denied"))
                    })
                    .into(),
                    Section::new("")
                        .hidden(state("period").is("month"))
                        .schema(|_: Context| async move {
                            Ok([Text::new("Conditional")
                                .key("conditional")
                                .poll(Duration::from_secs(1))])
                        })
                        .into(),
                ],
            ),
            CustomComponent::new("polling-card", ())
                .key("custom")
                .poll(Duration::from_millis(250))
                .schema([Text::new("Service ready")]),
            Action::new("open").modal(
                Modal::new().schema((
                    Text::new("Modal total")
                        .key("modalTotal")
                        .poll(Duration::from_secs(1)),
                    Form::new("filters").schema((
                        TextInput::new("period"),
                        Text::new(|context: Context| async move {
                            Ok(context.get_string("period").unwrap_or_default())
                        })
                        .key("amount")
                        .poll(Duration::from_secs(1)),
                    )),
                )),
            ),
        )),
        Page::new("record-updates").content((
            Section::new("Summary")
                .key("summary")
                .subject(Subject::of::<Post>().resolve_using(|_| async {
                    Ok(Post {
                        id: 7,
                        ..Default::default()
                    })
                }))
                .realtime(|context: Context| async move {
                    Ok(context.subject::<Post>()?.is_some_and(|post| post.id == 7))
                })
                .schema([Text::new("Published")]),
            CustomComponent::new(
                "text",
                json!({
                    "content": "Static", "color": "gray",
                    "size": null, "weight": null, "badge": false
                }),
            )
            .key("static")
            .method("refreshSubject", |_, _: IgnoredAny| async { Ok("custom") })
            .realtime(true)
            .realtime(false),
        )),
        Page::new("shipment").content([Text::new(|context: Context| async move {
            let shipment = context.subject::<Value>()?.expect("shipment");
            Ok(shipment["status"].as_str().expect("status").to_owned())
        })
        .key("status")
        .subject(json!({"id": 7, "status": "In transit"}))
        .subject_key(|context: Context| async move {
            let shipment = context.subject::<Value>()?.expect("shipment");
            Ok(format!("shipments.{}", shipment["id"]))
        })
        .realtime(true)]),
        tables::live_tasks(),
        Page::new("live-list")
            .content([Text::new("Open posts").key("open").realtime_list("posts")]),
        tables::enum_presentation(),
        source_table,
        tables::page(),
        tables::header(),
        tables::layout(),
        tables::record_styles(),
        tables::record_actions(),
        tables::cell_targets(),
        tables::approvals(),
        tables::ticket_desk(),
        tables::filters(),
        tables::select_filters(),
        tables::dates(),
        tables::booleans(),
        tables::numbers(),
        tables::ternary(),
        tables::text_columns(),
        tables::column_layout(),
        tables::icon_columns(),
        tables::color_columns(),
        tables::image_columns(),
        timeline::page(),
        Page::new("discussions").content((
            Timeline::new().sources([
                Discussion::<User>::for_page().authorize_using(|_, _| async { Ok(true) })
            ]),
            CollaborationCenter::new(),
        )),
        Page::new("numbers").title("Numbers").content([numbers()]),
        persistence::page(),
        persistence::manual_edit(),
        member_roles::page(),
        member_roles::filters_page(),
        item_defaults(),
        record_items(),
        Page::new("text-colors").content([text_colors()]),
        Page::new("custom-colors").content([custom_colors()]),
        Page::new("radio").content([Form::new("settings").schema([
            Radio::new("status")
                .options([
                    ("draft", "Draft"),
                    ("published", "Published"),
                    ("archived", "Archived"),
                ])
                .descriptions([("draft", "Not visible")])
                .disable_option_when(|_, value, _| async move { Ok(value == "archived") })
                .cards(true)
                .required(true),
            Radio::new("notify").boolean().inline(true),
        ])]),
        typed_radios(),
        checkbox_list(),
        toggle_buttons(),
        color_picker(),
        checkboxes(),
        toggles(),
        selects(),
        select_actions(),
        select_labels(),
        select_groups(),
        select_siblings(),
        select_counts(),
        typed_choices(),
        repeater_counts(),
        option_predicates(),
        text_inputs(),
        Page::new("rich-editor").content([recording(
            "post",
            vec![
                RichEditor::new("body")
                    .rich_content(RichContent::new().json(true))
                    .json(false)
                    .required(true)
                    .max_length(12)
                    .placeholder("Write a post…")
                    .after_state_updated(|context: Context| async move {
                        context.set("summary", context.old().clone());
                        Ok(())
                    })
                    .into(),
                RichEditor::new("summary")
                    .default("<p>Draft</p>")
                    .rich_content(RichContent::new().json(true).link_protocols(["https"]))
                    .min_length(2)
                    .into(),
            ],
        )]),
        rich_editor_formatting(),
        rich_editor_attachments(),
        rich_editor_blocks(),
        rich_editor_mentions(),
        field_bases(),
        field_slots(),
        field_wrapper(),
        entry_wrapper(),
        Page::new("upload-access").content([
            Form::new("files").schema((
                FileUpload::new("documents").upload(documents.clone()),
                FileUpload::new("receipts").upload(receipts),
                FileUpload::new("restricted").upload(restricted),
                FileUpload::new("hidden")
                    .upload(documents.clone())
                    .hidden(true),
                FileUpload::new("disabled")
                    .upload(documents.clone())
                    .disabled(true),
                TextInput::new("ordinary"),
                FileUpload::new("sibling").upload(documents.clone()),
                FileUpload::new("photo")
                    .key("archive.photo")
                    .upload(documents.clone()),
                Repeater::new("rows").default_items(0).key("archive.rows"),
            )),
            Form::new("files.archive")
                .schema([FileUpload::new("documents").upload(documents.clone())]),
        ]),
        Page::new("file-upload").content([Form::new("files")
            .schema([
                FileUpload::new("cover")
                    .upload(documents.clone())
                    .required(true),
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
        text_presentation(),
        callouts(),
        empty_states(),
        icons(),
        Page::new("repeater-simple-invalid").content([Form::new("form").schema([Section::new(
            "Dynamic",
        )
        .schema(|_| async {
            Ok(vec![Component::from(
                Repeater::new("items")
                    .default_items(0)
                    .simple(TextInput::new("value"))
                    .record_identity(true),
            )])
        })])]),
        fill_callbacks::page(),
        fill_callbacks::error_page(),
        expression_basics(),
        Page::new("lock-resolution").content([lock_resolution()]),
        derived(),
        Page::new("validation").content([validation()]),
        Page::new("validation-shortcuts").content([validation_shortcuts()]),
        expression_reads(),
        regressions_page(),
        select_defaults::page(),
        Page::new("protected-defaults").content((
            recording(
                "form",
                vec![
                    Repeater::new("items")
                        .default_items(0)
                        .schema((
                            TextInput::new("kind")
                                .disabled(true)
                                .default("K")
                                .submitted_when_disabled(true),
                            TextInput::new("code")
                                .disabled(true)
                                .default(|context: Context| async move {
                                    Ok(format!(
                                        "from-{}",
                                        context.get_string("kind").unwrap_or_default()
                                    ))
                                })
                                .submitted_when_disabled(true),
                        ))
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
            ),
            Form::new("hooks").schema((
                TextInput::new("category").after_state_updated(|context: Context| async move {
                    context.set("category", "hooked");
                    Ok(())
                }),
                Repeater::new("items")
                    .default_items(0)
                    .schema([TextInput::new("code").disabled(true).default(
                        |context: Context| async move {
                            Ok(format!(
                                "from-{}",
                                context.get_string("/category").unwrap_or_default()
                            ))
                        },
                    )]),
            )),
            recording(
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
            ),
            settled_defaults("settled-sibling", true, false),
            settled_defaults("settled-alone", false, false),
            settled_defaults("settled-helper", false, true),
            recording(
                "settled-label",
                vec![
                    TextInput::new("plan")
                        .hidden(true)
                        .submitted_when_hidden(true)
                        .into(),
                    Repeater::new("items")
                        .default_items(0)
                        .schema((
                            TextInput::new("label").default(|context: Context| async move {
                                Ok(format!(
                                    "label-{}",
                                    context.get_string("../../plan").unwrap_or_default()
                                ))
                            }),
                            TextInput::new("code")
                                .disabled(true)
                                .submitted_when_disabled(true)
                                .default(|context: Context| async move {
                                    Ok(format!(
                                        "code-{}",
                                        context.get_string("label").unwrap_or_default()
                                    ))
                                }),
                        ))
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
            recording(
                "new-defaults",
                vec![
                    TextInput::new("source")
                        .disabled(
                            |context: Context| async move { Ok(context.get("phase") == "review") },
                        )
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
                                return Ok(Vec::<Component>::new());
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
                                            return Ok(Vec::<Component>::new());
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
                            if context.get("phase") == "assign" || context.get("phase") == "invalid"
                            {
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
                                return Ok(Vec::<Component>::new());
                            }
                            Ok(vec![
                                TextInput::new("choice")
                                    .default(|context: Context| async move {
                                        Ok(context.get_string("source").unwrap_or_default())
                                    })
                                    .into(),
                                Select::new("switching")
                                    .multiple(|context: Context| async move {
                                        Ok(context.get("choice") == "b")
                                    })
                                    .options([("7", "Seven"), ("8", "Eight")])
                                    .into(),
                                Section::new("Converted")
                                    .schema(|context: Context| async move {
                                        if context.get("mode") != "7" {
                                            return Ok(Vec::<Component>::new());
                                        }
                                        Ok(vec![
                                            TextInput::new("after_conversion")
                                                .required(true)
                                                .default(|context: Context| async move {
                                                    Ok(context
                                                        .get_string("source")
                                                        .unwrap_or_default())
                                                })
                                                .into(),
                                            Select::new("pick")
                                                .options([("7", "Seven")])
                                                .default("7")
                                                .into(),
                                            EmptyList::new("cleared").into(),
                                            TextInput::new("confirmation")
                                                .required(true)
                                                .default("confirmed")
                                                .into(),
                                            Repeater::new("rows")
                                                .default_items(0)
                                                .schema([
                                                    TextInput::new("name")
                                                        .default("fallback")
                                                        .fill_using(
                                                            |_: Context, value: Value| async move {
                                                                Ok(Value::String(format!(
                                                                    "filled:{}",
                                                                    value
                                                                        .as_str()
                                                                        .unwrap_or_default()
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
            .fill_using(|_| async {
                Ok(json!({ "mode": "draft", "source": "b", "phase": "draft" }))
            }),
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
                            Ok(
                                if context.get("mode") == "review"
                                    && context.get("trigger") == json!(7)
                                {
                                    InputType::Integer
                                } else {
                                    InputType::Text
                                },
                            )
                        })
                        .disabled(
                            |context: Context| async move { Ok(context.get("mode") == "review") },
                        )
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
                        .disabled(
                            |context: Context| async move { Ok(context.get("mode") == "review") },
                        )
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
                        .disabled(
                            |context: Context| async move { Ok(context.get("mode") == "review") },
                        )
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
                        .hidden(
                            |context: Context| async move { Ok(context.get("mode") == "review") },
                        )
                        .submitted_when_hidden(true)
                        .into(),
                    Repeater::new("rows")
                        .default_items(0)
                        .disabled(
                            |context: Context| async move { Ok(context.get("mode") == "review") },
                        )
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
                                return Ok(Vec::<Component>::new());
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
        )),
    ])
}

fn schema_layout() -> Page {
    Page::new("schema-layout").content(
        Schema::new((
            Section::new("Empty").key("empty").columns(4),
            Section::new("Hidden")
                .key("hidden")
                .column_span_full()
                .hidden(true)
                .schema(Schema::new([Text::new("Never sent")]).columns(4)),
            Form::new("layout")
                .column_span(2)
                .column_span_full()
                .fill_using(|_| async { Ok(json!({ "contacts": { "i1": {} } })) })
                .columns([(Breakpoint::Md, 2)])
                .gap(false)
                .schema((
                    TextInput::new("mode")
                        .default("wide")
                        .live(true)
                        .partially_render_components_after_state_updated(["details"]),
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
                        }),
                    Repeater::new("contacts")
                        .default_items(0)
                        .cloneable(true)
                        .columns(2)
                        .schema([
                            TextInput::new("city").default("York"),
                            TextInput::new("country").default("GB"),
                        ]),
                )),
            Form::new("other").schema([TextInput::new("first").default("Separate")]),
        ))
        .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
        .dense(true),
    )
}

fn grid() -> Page {
    let wide = state("mode").is("wide");
    let fields = Grid::new()
        .key("fields")
        .grid_container(|context: Context| async move { Ok(context.get("mode") == "wide") })
        .columns([(Breakpoint::ContainerMd, 2), (Breakpoint::FallbackMd, 2)])
        .columns(
            |context: Context| async move { Ok(if context.get("mode") == "wide" { 4 } else { 1 }) },
        )
        .gap(|context: Context| async move { Ok(context.get("mode") == "wide") })
        .dense(true)
        .schema((
            TextInput::new("city")
                .default("York")
                .column_span([(Breakpoint::Sm, Span::Count(1))])
                .column_span(when(
                    wide.clone(),
                    Responsive::<Span>::from(2),
                    Responsive::from([(Breakpoint::Default, Span::Full)]),
                ))
                .column_start(|context: Context| async move {
                    Ok(if context.get("mode") == "wide" { 2 } else { 1 })
                })
                .column_order([(Breakpoint::ContainerMd, -1), (Breakpoint::FallbackMd, 0)]),
            CustomComponent::new("custom", ())
                .key("summary")
                .column_span(|context: Context| async move {
                    Ok(if context.get("mode") == "wide" { 1 } else { 2 })
                })
                .column_order(|context: Context| async move {
                    Ok(if context.get("mode") == "wide" { 0 } else { -1 })
                })
                .columns(when(
                    wide,
                    Responsive::from([(Breakpoint::ContainerLg, 2)]),
                    Responsive::<usize>::from(1),
                ))
                .schema([Section::new("Address").heading_level(HeadingLevel::H2)]),
        ));

    Page::new("grid").content(
        Schema::new([Form::new("profile")
            .columns(|context: Context| async move {
                Ok(if context.get("address.mode") == "wide" {
                    3
                } else {
                    1
                })
            })
            .schema((
                Group::new((
                    TextInput::new("mode")
                        .default("wide")
                        .live(true)
                        .partially_render_components_after_state_updated(["fields"]),
                    fields,
                ))
                .key("contact")
                .state_path("address")
                .extra_attributes([("data-group", "contact")]),
                Grid::new().schema([Section::new("Notes")]),
            ))])
        .root_heading_level(3),
    )
}

fn flex_layout() -> Page {
    Page::new("flex-layout").content([recording(
        "profile",
        vec![
            TextInput::new("mode")
                .default("wide")
                .live(true)
                .partially_render_components_after_state_updated(["row"])
                .into(),
            Flex::new(
                Schema::new((
                    TextInput::new("name")
                        .default("Ada")
                        .required(true)
                        .grow(state("/mode").is("wide")),
                    CustomComponent::new("custom", ())
                        .key("custom")
                        .grow(|context: Context| async move {
                            Ok(context.get_string("/mode").as_deref() != Some("wide"))
                        })
                        .schema([
                            TextInput::new("city")
                                .default("York")
                                .required(true)
                                .grow(false),
                            TextInput::new("secret").default("Hidden").hidden(true),
                        ]),
                ))
                .dense(true),
            )
            .key("row")
            .state_path("details")
            .from(when(
                state("/mode").is("wide"),
                Breakpoint::Md,
                Breakpoint::Xl,
            ))
            .alignment(|context: Context| async move {
                Ok(if context.get_string("/mode").as_deref() == Some("wide") {
                    Alignment::Between
                } else {
                    Alignment::End
                })
            })
            .vertically_align_end()
            .into(),
            Flex::new(Schema::new((
                Text::new("Intrinsic").grow(false).without_grow(),
                Action::new("save"),
                ActionGroup::new("more").grow(true),
            )))
            .key("defaults")
            .from(Breakpoint::Xl)
            .without_from()
            .align_center()
            .align_start()
            .vertically_align_end()
            .vertically_align_start()
            .into(),
        ],
    )])
}

fn typed_radios() -> Page {
    Page::new("typed-radios").content([recording(
        "choices",
        vec![
            Radio::new("status").options(OrderStatus::VARIANTS).into(),
            Radio::new("priority")
                .options(|_: Context| async {
                    Ok(vec![
                        SelectOption::new(0, "Normal"),
                        SelectOption::new(1, "High").disabled(true),
                    ])
                })
                .into(),
            Radio::new("public")
                .options([(false, "Private"), (true, "Public")])
                .into(),
            Radio::new("notify").boolean().into(),
            Radio::new("stage")
                .options([SelectOption::new(2, "Archived").disabled(true)])
                .disabled(true)
                .submitted_when_disabled(true)
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "status": OrderStatus::Shipped,
            "priority": 0,
            "public": false,
            "notify": false,
            "stage": 2,
        }))
    })])
}

/// Checkbox lists with descriptions, disabled options, a grid, search, bulk toggles and item
/// limits, and with an enum's and numbers as options, refilling with their last submission.
fn checkbox_list() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);

    Page::new("checkbox-list").content([recording_into(
        "choices",
        vec![
            CheckboxList::new("technologies")
                .options([
                    ("tailwind", "Tailwind CSS"),
                    ("alpine", "Alpine.js"),
                    ("laravel", "Laravel"),
                    ("livewire", "Livewire"),
                ])
                .descriptions([("tailwind", "A utility-first CSS framework.")])
                .disable_option_when(|_, value, _| async move { Ok(value == "livewire") })
                .columns([(Breakpoint::Md, 2)])
                .grid_direction(GridDirection::Row)
                .searchable(true)
                .search_prompt("Search technologies")
                .bulk_toggleable(true)
                .min_items(1)
                .max_items(2)
                .into(),
            CheckboxList::new("statuses")
                .options(OrderStatus::VARIANTS)
                .bulk_toggleable(true)
                .select_all_action(|action: Action| action.label("Select every status"))
                .into(),
            CheckboxList::new("priorities")
                .options([SelectOption::new(1, "Low"), SelectOption::new(2, "High")])
                .into(),
            CheckboxList::new("plain")
                .options([("a", "A"), ("b", "B")])
                .required(true)
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move {
            Ok(values.unwrap_or_else(|| {
                json!({
                    "technologies": ["tailwind"],
                    "statuses": [OrderStatus::Shipped],
                    "priorities": [2],
                    "plain": null,
                })
            }))
        }
    })])
}

/// Toggle buttons with an enum's colors and icons, the boolean shortcut, typed values, layout
/// settings and a multiple choice, refilling with their last submission.
fn toggle_buttons() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);

    Page::new("toggle-buttons").content([recording_into(
        "choices",
        vec![
            ToggleButtons::new("shipping")
                .options(ShippingStatus::VARIANTS)
                .colors([("pending", Color::Warning)])
                .tooltips([("sent", "Already with the carrier.")])
                .disable_option_when(|_, value, _| async move { Ok(value == "sent") })
                .required(true)
                .into(),
            ToggleButtons::new("liked").boolean().grouped(true).into(),
            ToggleButtons::new("priority")
                .options([SelectOption::new(0, "Normal"), SelectOption::new(1, "High")])
                .icons([
                    ("0", Heroicon::OutlinedMinus),
                    ("1", Heroicon::OutlinedArrowUp),
                ])
                .hidden_button_labels(true)
                .inline(true)
                .size(Size::Small)
                .into(),
            ToggleButtons::new("technologies")
                .multiple(true)
                .options([
                    ("tailwind", "Tailwind CSS"),
                    ("alpine", "Alpine.js"),
                    ("laravel", "Laravel"),
                ])
                .columns([(Breakpoint::Md, 2)])
                .grid_direction(GridDirection::Row)
                .full_width(true)
                .required(true)
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move {
            Ok(values.unwrap_or_else(|| {
                json!({
                    "shipping": ShippingStatus::Shipped,
                    "liked": false,
                    "priority": 0,
                    "technologies": ["laravel"],
                })
            }))
        }
    })])
}

/// Color pickers in each format, with preset colors, the eye dropper, copying, read-only state
/// and format rules, including inside a simple repeater, refilling with their last submission.
fn color_picker() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);

    Page::new("color-picker").content([recording_into(
        "colors",
        vec![
            ColorPicker::new("brand")
                .preset_colors([
                    ColorPickerPreset::new("#ef4444").label("Red"),
                    ColorPickerPreset::new("#3b82f6").label("Blue"),
                    ColorPickerPreset::new("#111827"),
                ])
                .eye_dropper(true)
                .copyable(true)
                .copy_message("Copied!")
                .regex("^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$")
                .required(true)
                .into(),
            ColorPicker::new("accent")
                .hsl()
                .placeholder("hsl(210, 80%, 50%)")
                .into(),
            ColorPicker::new("overlay")
                .rgba()
                .regex(r"^rgba\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d*(?:\.\d+)?)\)$")
                .into(),
            ColorPicker::new("border").rgb().read_only(true).into(),
            Repeater::new("palette")
                .simple(ColorPicker::new("color").hex_color())
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move {
            Ok(values.unwrap_or_else(|| {
                json!({
                    "brand": "#3b82f6",
                    "accent": null,
                    "overlay": "rgba(0, 0, 0, 0.5)",
                    "border": "rgb(229, 231, 235)",
                    "palette": ["#ffffff"],
                })
            }))
        }
    })])
}

/// Selects whose options hold an enum, a number and a boolean, filled with typed values.
fn typed_choices() -> Page {
    Page::new("typed-choices").content([recording(
        "choices",
        vec![
            Select::new("status").options(OrderStatus::VARIANTS).into(),
            Select::new("priority")
                .options([(1, "Low"), (2, "High")])
                .into(),
            Select::new("public")
                .boolean()
                .boolean_true_label("Public")
                .boolean_false_label("Private")
                .into(),
            Select::new("statuses")
                .multiple(true)
                .options(OrderStatus::VARIANTS)
                .into(),
            Select::new("stage")
                .options([
                    SelectOption::new(1, "Archived").disabled(true),
                    SelectOption::new(2, "Active"),
                ])
                .disabled(true)
                .submitted_when_disabled(true)
                .into(),
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, _: Vec<String>| async {
                    Ok(vec![SelectOption::new(7, "Ada")])
                })
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "status": OrderStatus::Shipped,
            "priority": 2,
            "public": false,
            "statuses": [OrderStatus::Pending],
            "stage": 1,
            "owner": 7,
        }))
    })])
}

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum OrderStatus {
    Pending,
    Shipped,
}

impl HasLabel for OrderStatus {
    fn label(&self) -> String {
        match self {
            Self::Pending => "Pending",
            Self::Shipped => "Shipped",
        }
        .to_owned()
    }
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
        (
            TextInput::new("mode"),
            Select::new("tags")
                .multiple(true)
                .options(options())
                .min_items(1)
                .max_items(3),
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
                ]),
            Select::new("following")
                .multiple(true)
                .options(options())
                .min_items(|context: Context| async move {
                    Ok((context.get_string("mode").as_deref() == Some("strict")).then_some(1))
                })
                .max_items(when(strict(), Some(1), Some(3)))
                .max_items_message(when(strict(), "Strict mode allows one.", "")),
            Select::new("single").options(options()).min_items(2),
            Select::new("remote")
                .multiple(true)
                .max_items(200)
                .validation_messages([("max", "Remote allows :max.")])
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), value))
                        .collect())
                }),
        ),
    )])
}

/// Repeaters with fixed, callback and expression item counts, beside required, disabled, hidden,
/// nested and processing-limited ones.
fn repeater_counts() -> Page {
    let repeater = |name: &str| {
        Repeater::new(name)
            .default_items(0)
            .schema([TextInput::new("name")])
    };

    Page::new("repeater-counts").content([accepting(
        "counts",
        (
            TextInput::new("mode"),
            repeater("members")
                .cloneable(true)
                .min_items(1)
                .max_items(3),
            repeater("worded")
                .min_items(2)
                .max_items(2)
                .validation_messages([
                    ("min", "Add at least :min."),
                    ("max", "Keep at most :max."),
                ]),
            repeater("following")
                .min_items(|context: Context| async move {
                    Ok((context.get_string("mode").as_deref() == Some("strict")).then_some(1))
                })
                .max_items(when(state("mode").is("strict"), Some(1), Some(3))),
            repeater("needed").required(true).min_items(2),
            repeater("locked").disabled(true).min_items(2),
            repeater("concealed").hidden(true).min_items(2),
            Repeater::new("teams")
                .default_items(0)
                .schema([repeater("members").min_items(1)]),
            repeater("capped").max_items(1).max_items_for_processing(2),
        ),
    )])
}

fn derived() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);
    Page::new("derived").content([recording_into(
        "form",
        vec![
            TextInput::new("title")
                .live(true)
                .after_state_updated(|context| async move {
                    context.set("slug", "hook");
                    Ok(())
                })
                .into(),
            TextInput::new("slug")
                .disabled(true)
                .submitted_when_disabled(true)
                .derive_using(|context| async move {
                    Ok(context
                        .get_string("title")
                        .unwrap_or_default()
                        .to_lowercase())
                })
                .required(true)
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move { Ok(values.unwrap_or_else(|| json!({"title": "First", "slug": "stored"}))) }
    })])
}

/// Checkboxes that fill from loose values, validate as accepted or declined, and fix a
/// repeater's items, refilling with their last submission.
fn checkboxes() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);
    let strict = || state("strict").is_true();

    Page::new("checkboxes").content([recording_into(
        "checkboxes",
        vec![
            Checkbox::new("terms")
                .one_of(["1"])
                .same("locked")
                .accepted(true)
                .show_all_validation_messages(true)
                .validation_messages([("accepted", "Accept the :attribute to continue.")])
                .into(),
            Checkbox::new("newsletter").accepted(true).accepted(false).into(),
            Checkbox::new("minor")
                .declined(true)
                .declined(|context: Context| async move { Ok(context.get("strict") == true) })
                .show_all_validation_messages(true)
                .into(),
            Checkbox::new("confirmed").required(true).show_all_validation_messages(true).into(),
            Checkbox::new("stacked").inline(strict()).inline(false).into(),
            Checkbox::new("strict").into(),
            Checkbox::new("consent")
                .accepted(true)
                .same("strict")
                .accepted(strict())
                .inline(strict())
                .into(),
            Checkbox::new("locked")
                .default(value(true).is_true())
                .disabled(true)
                .inline_label(|_: Context| async { Ok(true) })
                .inline(|_: Context| async {
                    Err(laravel::Error::msg("an inline label overrides the checkbox layout"))
                })
                .into(),
            Repeater::new("members")
                .default_items(0)
                .schema([
                    Checkbox::new("lead")
                        .fix_indistinct_state(false)
                        .declined(state("active").is(false))
                        .fix_indistinct_state(true)
                        .after_state_updated(|context| async move {
                            context.set("/strict", context.get("/members.a.lead") == false);
                            Ok(())
                        }),
                    Checkbox::new("active")
                        .fix_indistinct_state(true)
                        .fix_indistinct_state(false),
                ])
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move {
            Ok(values.unwrap_or_else(
                || json!({ "terms": "true", "newsletter": 1, "minor": "0", "confirmed": null, "stacked": "1", "strict": "false" }),
            ))
        }
    })])
}

/// Toggles with default and custom icons, colors and label positions, that validate as
/// accepted or declined and fix a repeater's items, refilling with their last submission.
fn toggles() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);

    Page::new("toggles").content([recording_into(
        "toggles",
        vec![
            Toggle::new("admin").into(),
            Toggle::new("alerts")
                .on_icon("heroicon-m-bell")
                .off_icon("heroicon-m-bell-slash")
                .on_color(Color::Success)
                .off_color(Color::Danger)
                .inline(false)
                .into(),
            Toggle::new("beta")
                .on_icon(|_: Context| async { Ok("heroicon-m-beaker".to_owned()) })
                .on_color(when(
                    state("admin").is_true(),
                    Color::Warning,
                    Color::Primary,
                ))
                .off_color(Color::Gray)
                .into(),
            Toggle::new("terms").accepted(true).into(),
            Toggle::new("minor").declined(true).into(),
            Toggle::new("owner").inline_label(true).into(),
            Toggle::new("consent")
                .accepted(state("admin").is_true())
                .into(),
            Toggle::new("confirmed").required(true).into(),
            Toggle::new("locked").default(true).disabled(true).into(),
            Repeater::new("members")
                .default_items(0)
                .schema([Toggle::new("lead").fix_indistinct_state(true)])
                .into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move { Ok(values.unwrap_or_else(|| json!({ "admin": "1", "beta": 0 }))) }
    })])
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
        (
            Select::new("nested")
                .options([
                    SelectOption::new("top", "Top"),
                    SelectOption::group("In process", [("draft", "Draft"), ("review", "Review")]),
                ])
                .disable_option_when(|_, value: String, _| async move { Ok(value == "review") }),
            Select::new("grouped")
                .multiple(true)
                .options([SelectOption::group(
                    "Reviewed",
                    [
                        SelectOption::new("published", "Published"),
                        SelectOption::new("rejected", "Rejected").disabled(true),
                    ],
                )]),
            Select::new("remote")
                .searchable(true)
                .options(SelectOptions::remote(|_, search| async move {
                    let Some(search) = search else {
                        return Ok(Vec::new());
                    };
                    Ok(vec![SelectOption::group(
                        "People",
                        [("1", format!("Ada {search}"))],
                    )])
                }))
                .get_option_labels_using(|_, _| async {
                    Ok(vec![SelectOption::group("People", [("1", "Ada")])])
                }),
        ),
    )])
}

fn select_labels() -> Page {
    let label = || HtmlString::new("<strong>Ada &amp; Eve</strong><br>Owner");
    Page::new("select-labels").content([accepting(
        "form",
        [
            Select::new("local")
                .default("7")
                .options([
                    SelectOption::new("7", label()),
                    SelectOption::new("8", "<b>Literal</b>"),
                ])
                .disable_option_when(|_, _, label| async move { Ok(label == "Ada & Eve Owner") }),
            Select::new("remote")
                .multiple(true)
                .default(["7", "9"])
                .searchable(true)
                .options(SelectOptions::remote(move |_, search| async move {
                    Ok(search
                        .map(|_| SelectOption::new("7", label()))
                        .into_iter()
                        .collect())
                }))
                .get_option_labels_using(move |_, values| async move {
                    Ok(values
                        .into_iter()
                        .filter(|value| value == "7")
                        .map(|value| SelectOption::new(value, label()))
                        .collect())
                }),
        ],
    )])
}

#[derive(Deserialize)]
struct Person {
    name: String,
}

fn select_actions() -> Page {
    let initial = [("0", "Ada"), ("1", "Grace"), ("2", "Alan"), ("3", "Lin")];
    let people = Arc::new(Mutex::new(BTreeMap::from(
        initial.map(|(id, name)| (id.to_owned(), name.to_owned())),
    )));
    let labels = Arc::clone(&people);
    let fill = Arc::clone(&people);
    let create = Arc::clone(&people);
    let form = [TextInput::new("name").required(true)];

    let locked = Form::new("locked")
        .disabled(true)
        .schema([Select::new("owner")
            .default("0")
            .options(initial)
            .edit_option_form(form.clone())]);

    Page::new("select-actions").content([
        Form::new("form").schema((
            Select::new("owner")
                .disabled(state("title").is("locked"))
                .searchable(true)
                .options(SelectOptions::remote(move |_, search| async move {
                    Ok(search.map_or_default(|_| initial.map(SelectOption::from).to_vec()))
                }))
                .get_option_labels_using(move |_, values| {
                    let people = labels.lock().expect("people");
                    let options = values
                        .iter()
                        .filter_map(|value| {
                            people.get(value).map(|name| SelectOption::new(value, name))
                        })
                        .collect();
                    async move { Ok(options) }
                })
                .disable_option_when(|_, value, _| async move { Ok(value == "2") })
                .manage_option_form(form.clone())
                .edit_option_action(|_: Context, action: Action, value: String| async move {
                    Ok(action.authorize(value != "3"))
                })
                .fill_edit_option_action_form_using(move |_, value| {
                    let data = json!({"name": fill.lock().expect("people")[&value]});
                    async move { Ok(data) }
                })
                .create_option_using(move |_, data: Person| {
                    create
                        .lock()
                        .expect("people")
                        .insert("4".to_owned(), data.name);
                    async { Ok(4) }
                })
                .update_option_using(move |_, value, data: Person| {
                    people.lock().expect("people").insert(value, data.name);
                    async { Ok(()) }
                }),
            Select::new("members")
                .multiple(true)
                .options(initial)
                .max_items(2)
                .manage_option_form(form)
                .create_option_using(|_, _: Value| async { Ok("1") }),
            TextInput::new("title"),
        )),
        locked,
    ])
}

/// Selects with fixed messages, callback messages, and expression messages.
fn selects() -> Page {
    let portuguese = || state("mode").is("pt");

    let tuning = accepting(
        "tuning",
        (
            Select::new("initial")
                .options_limit(when(state("limited").is("b"), 5_u32, 2_u32))
                .search_debounce(|context: Context| async move {
                    context.set("limited", "debounce");
                    Ok(Duration::from_millis(500))
                })
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    if let Some(search) = search {
                        return Ok(vec![SelectOption::new("3", format!("Match {search}"))]);
                    }
                    context.set("limited", "options");
                    let initial = [("1", "Ada"), ("2", "Grace")];
                    Ok(initial.map(SelectOption::from).into())
                }))
                .selectable_placeholder(|context: Context| async move {
                    Ok(context.get_string("limited").as_deref() == Some("b"))
                })
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("User {value}")))
                        .collect())
                }),
            Select::new("limited")
                .searchable(true)
                .options_limit(1)
                .search_values(state("initial").is("7"))
                .options([("a", "Alpha"), ("b", "Beta")]),
            Select::new("projects")
                .multiple(true)
                .options_limit(2)
                .searchable(true)
                .options(SelectOptions::paginated(
                    |_, search, page, per_page| async move {
                        let search = search.as_deref().unwrap_or("Browse");
                        let south = format!("{search} South");
                        let projects = [("1", search), ("2", search), ("3", south.as_str())];
                        let has_more = page * per_page < projects.len() as u64;
                        let options = projects
                            .into_iter()
                            .skip(usize::try_from((page - 1) * per_page)?)
                            .take(usize::try_from(per_page)?);
                        let group = SelectOption::group("Projects", options);
                        Ok(SelectOptionPage::new([group], has_more))
                    },
                ))
                .disable_option_when(|_, value, _| async move { Ok(value == "3") })
                .get_option_labels_using(|_, values| async move {
                    Ok(
                        [("1", "Oak"), ("2", "Oak"), ("3", "Oak South"), ("4", "Elm")]
                            .into_iter()
                            .filter(|(value, _)| values.iter().any(|chosen| chosen == value))
                            .map(SelectOption::from)
                            .collect(),
                    )
                }),
        ),
    )
    .fill_using(|_| async { Ok(json!({ "initial": "7", "limited": "b" })) });

    Page::new("selects").content((
        accepting(
            "messages",
            (
                TextInput::new("mode"),
                Select::new("plain").options([("a", "A")]),
                Select::new("worded")
                    .selectable_placeholder(false)
                    .native(false)
                    .loading_placeholder("Loading statuses…")
                    .no_options_message("No statuses yet.")
                    .no_search_results_message("No matching statuses.")
                    .search_prompt("Type a status.")
                    .searching_message("Looking for statuses…"),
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
                    }),
                Select::new("following")
                    .selectable_placeholder(portuguese())
                    .no_search_results_message(when(portuguese(), "Nenhuma opção.", "")),
            ),
        ),
        tuning,
    ))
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
            .searchable(true)
            .options(SelectOptions::remote(move |context, search| async move {
                context.set("mode", "mutated");
                Ok(search.map_or_default(|_| options()))
            }))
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
                .default_items(0)
                .schema((
                    TextInput::new("mode").live(true),
                    Select::new("local")
                        .options(options())
                        .disable_option_when(disable),
                    remote("remote"),
                ))
                .into(),
        ],
    )])
}

fn regressions_page() -> Page {
    fn options() -> Vec<SelectOption> {
        vec![
            SelectOption::new("0", "Zero"),
            SelectOption::new("00", "Double zero"),
            SelectOption::new("01", "Leading one"),
            SelectOption::new("1", "One"),
        ]
    }
    let resolve = |_: Context, _: Vec<String>| async { Ok(options()) };
    let remote =
        SelectOptions::remote(|_, search| async move { Ok(search.map_or_default(|_| options())) });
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
                    .schema((
                        TextInput::new("value"),
                        Repeater::new("groups")
                            .default_items(0)
                            .schema([Repeater::new("members")
                                .default_items(0)
                                .schema([TextInput::new("value")])]),
                    ))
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
                    .default_items(0)
                    .key(owner)
                    .submitted(owner == "kept")
                    .schema((
                        TextInput::new(name).rules([Rule::min_length(3)]),
                        Repeater::new("members")
                            .default_items(0)
                            .schema([TextInput::new(name).rules([Rule::min_length(3)])]),
                    ))
                    .into(),
            );
        }
        recording(key, schema)
    };

    Page::new("regressions").content((
        Form::new("partial").schema((
            TextInput::new("mode").default("on").live(true)
                .partially_render_components_after_state_updated(["vault.secret", "vault.rows", "control"])
                .after_state_updated(|context: Context| async move {
                    context.set("secret", "changed-secret");
                    context.set("rows.0.secret", "changed-row");
                    context.set("control", "checked");
                    Ok(())
                }),
            Section::new("Vault").key("vault")
                .hidden(|context: Context| async move { Ok(context.get_string("mode").as_deref() != Some("on")) })
                .schema((
                    TextInput::new("secret").default("server-secret"),
                    Repeater::new("rows").default_items(0).schema([TextInput::new("secret")]),
                )),
            TextInput::new("control").default("control"),
        )).fill_using(|_| async { Ok(json!({"rows": [{"secret": "server-row"}]})) }),
        owners("owners", ["a", "b"]),
        owners("reversed", ["b", "a"]),
        recording("identities", vec![
            Select::new("single").options(options()).live(true).into(),
            Select::new("multiple").multiple(true).options(options()).into(),
            Select::new("remote").searchable(true).options(remote.clone()).get_option_labels_using(resolve).into(),
            Select::new("remotes").multiple(true).searchable(true).options(remote).get_option_labels_using(resolve).into(),
        ]).fill_using(|_| async { Ok(json!({"single": "0", "multiple": ["0", "00", "01", "1"], "remote": "00", "remotes": ["0", "00", "01", "1"]})) }),
        submission_owners("excluded", ["omitted", "kept"]),
        submission_owners("excluded_reversed", ["kept", "omitted"]),
        Form::new("account"),
        Form::new("account.profile").schema([TextInput::new("name").default("Ada")]),
        dynamic_writer(),
        reload_failure(),
        reject_rows(),
    ))
}

fn reject_rows() -> Form {
    Form::new("reject_rows")
        .schema([Repeater::new("teams")
            .default_items(0)
            .schema([Repeater::new("members")
                .default_items(0)
                .schema([TextInput::new("email")])])])
        .submit_using(|_, _: Value| async {
            Err::<(), _>(
                InvalidInput::new()
                    .with("teams.0.members.1.email", "Already taken.")
                    .with("teams.4.members.0.email", "Unknown team.")
                    .into(),
            )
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
    Form::new("writer").schema((
        TextInput::new("trigger").after_state_updated(|context: Context| async move {
            context.set("mode", context.get("trigger"));
            Ok(())
        }),
        TextInput::new("mode"),
        TextInput::new("marker"),
        Section::new("Tools").schema(|context: Context| async move {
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
            Ok([tool])
        }),
    ))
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
    Page::new("expression-reads").content([Form::new("form").schema((
        Section::new("Vault")
            .state_path("vault")
            .hidden(true)
            .schema([TextInput::new("pin").default("4321")]),
        TextInput::new("email")
            .email()
            .required(true)
            .hidden(state("vault").is(json!({"pin": "4321"}))),
        Text::new(when(
            state("vault").is(json!({"pin": "4321"})),
            "exposed",
            "withheld",
        ))
        .key("audit"),
        Section::new("Address")
            .state_path("address")
            .schema([TextInput::new("city").default("Paris")]),
        Text::new(when(
            state("address").is_filled(),
            "container",
            "not a field",
        ))
        .key("container"),
        Text::new(when(state("address.city").is("Paris"), "Paris", "other")).key("city-report"),
    ))])
}

/// A text input's affixes, fixed, from a closure and from an expression.
fn affixes_form() -> Component {
    Form::new("affixes")
        .schema((
            TextInput::new("mode").live(true),
            TextInput::new("fixed")
                .prefix("https://")
                .suffix(".com")
                .inline_suffix(true)
                .prefix_icon(filament::Heroicon::GlobeAlt)
                .prefix_icon_color(filament::Color::Success),
            TextInput::new("callback").inline_suffix(true).suffix_icon(
                |context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("on") {
                        "heroicon-check-circle".to_owned()
                    } else {
                        String::new()
                    })
                },
            ),
            TextInput::new("expression")
                .prefix(when(state("mode").is("on"), "€", ""))
                .inline_prefix(state("mode").is("on")),
        ))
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

fn text_input_masks_form() -> Form {
    recording(
        "masks",
        vec![
            TextInput::new("country").live(true).into(),
            TextInput::new("phone")
                .tel()
                .mask("(999) 999-9999")
                .strip_characters(["(", ")", " ", "-"])
                .length(10)
                .into(),
            TextInput::new("amount")
                .numeric()
                .mask(Mask::money())
                .strip_characters(",")
                .min_value(0)
                .into(),
            TextInput::new("minutes")
                .integer()
                .mask("99")
                .suffix("min")
                .min_value(0)
                .max_value(59)
                .into(),
            TextInput::new("card")
                .mask(Mask::new("cardNumber").arguments(json!({ "issuer": "any" })))
                .into(),
            TextInput::new("postcode")
                .mask(when(state("country").is("GB"), "aa9 9aa", "99999"))
                .into(),
            TextInput::new("total")
                .mask(|context: Context| async move {
                    let is_british = context.get_string("country").as_deref() == Some("GB");

                    Ok(is_british.then(|| {
                        Mask::money()
                            .money_decimal_separator(",")
                            .money_precision(0)
                    }))
                })
                .into(),
        ],
    )
}

fn text_input_cleanup_form() -> Form {
    recording(
        "cleanup",
        vec![
            TextInput::new("symbol")
                .length(1)
                .validation_messages([("size", "Use one character.")])
                .into(),
            TextInput::new("amount")
                .numeric()
                .strip_characters(["$", ","])
                .trim(true)
                .length(4)
                .into(),
            TextInput::new("phone")
                .tel()
                .strip_characters("-")
                .tel_regex(|context: Context| async move {
                    let length = if context.get("symbol") == "🙂" {
                        4
                    } else {
                        3
                    };
                    Ok(format!("^[0-9]{{{length}}}$"))
                })
                .validation_messages([("regex", "Check the phone number.")])
                .into(),
            TextInput::new("password").password().into(),
            TextInput::new("note")
                .strip_characters("USD")
                .trim(true)
                .into(),
            Repeater::new("groups")
                .default_items(0)
                .schema([Repeater::new("members").default_items(0).schema((
                    Bag::new("code")
                        .strip_characters(|context: Context| async move {
                            let separator = if context.get("separator") == "#" {
                                "#"
                            } else {
                                "-"
                            };
                            Ok(vec![separator.to_owned()])
                        })
                        .trim(true)
                        .distinct()
                        .validation_messages([("distinct", "Use a different code.")]),
                    TextInput::new("separator"),
                    Select::new("roles")
                        .multiple(true)
                        .options([("a", "A"), ("b", "B"), ("c", "C")])
                        .distinct(),
                ))])
                .into(),
        ],
    )
}

fn textarea_form() -> Form {
    recording(
        "textarea",
        vec![
            Textarea::new("description")
                .rows(3)
                .cols(60)
                .autosize(true)
                .disable_grammarly(true)
                .autocomplete("off")
                .extra_input_attributes([("spellcheck", "false")])
                .autofocus(true)
                .live(true)
                .strip_characters("#")
                .trim(true)
                .min_length(2)
                .max_length(4)
                .into(),
            Textarea::new("reference")
                .read_only(true)
                .length(2)
                .validation_messages([("size", "Use two characters.")])
                .placeholder(|context: Context| async move {
                    Ok(context.get_string("description").unwrap_or_default())
                })
                .autosize(state("description").is("short"))
                .into(),
            Repeater::new("notes")
                .default_items(0)
                .schema([Textarea::new("body").trim(true).max_length(3)])
                .into(),
        ],
    )
}

fn rich_editor_attachments() -> Page {
    let content = RichContent::new().upload(
        Upload::new("photos")
            .scope_using(|_| async { Ok(Some("member".to_owned())) })
            .accepted_file_types(["image/png"])
            .max_size(1)
            .resolve_existing_using(|_, _| async { Ok(None) })
            .preview_url_using(|_, _| async { Ok(Some("/preview".to_owned())) }),
    );
    Page::new("rich-editor-attachments").content((
        Form::new("post")
            .schema([RichEditor::new("body")
                .rich_content(&content)
                .resizable_images(true)
                .save_uploaded_file_attachment_using(|_, _| async { Ok("7".to_owned()) })])
            .submit_using(|_, _: Value| async { Ok(()) }),
        TextEntry::new("preview")
            .rich_content(content)
            .state(r#"<img data-id="7" src="/fake" alt="Forest">"#),
    ))
}

struct HeroBlock;

impl RichContentCustomBlock for HeroBlock {
    fn id(&self) -> &'static str {
        "hero"
    }

    fn icon(&self) -> Option<String> {
        Heroicon::OutlinedPhoto.into()
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action.schema([
            TextInput::new("heading").required(true),
            TextInput::new("owner")
                .default("staff")
                .disabled(true)
                .submitted_when_disabled(true),
        ])
    }

    fn to_preview_html(&self, config: &Value) -> Option<String> {
        self.to_html(config, &json!({}))
    }

    fn to_html(&self, config: &Value, _: &Value) -> Option<String> {
        let heading = escape(config["heading"].as_str().unwrap_or_default());
        Some(format!(r#"<h2 class="hero">{heading}</h2>"#))
    }
}

struct DividerBlock;

impl RichContentCustomBlock for DividerBlock {
    fn id(&self) -> &'static str {
        "divider"
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action.requires_confirmation(true)
    }
}

fn rich_editor_blocks() -> Page {
    let content = RichContent::new()
        .json(true)
        .custom_blocks([HeroBlock.group("Layout"), DividerBlock.group("Layout")]);
    Page::new("rich-editor-blocks").content((
        recording("post", vec![RichEditor::new("body")
            .rich_content(&content)
            .custom_blocks_grid(true)
            .searchable_custom_blocks(true)
            .active_panel("customBlocks").into()]),
        TextEntry::new("preview")
            .rich_content(content)
            .state(r#"<div data-type="customBlock" data-id="hero" data-config="{&quot;heading&quot;:&quot;Sale&quot;}">Forged</div>"#),
    ))
}

fn rich_editor_mentions() -> Page {
    let people = [("01", "Ada"), ("0", "Lin")];
    let content = RichContent::new()
        .json(true)
        .merge_tags([("name", || "A & B")])
        .merge_tag_labels([("name", "Customer")])
        .mentions([
            MentionProvider::new("@")
                .get_search_results_using(move |_, search| async move {
                    Ok(people
                        .into_iter()
                        .filter(move |(_, name)| name.contains(&search)))
                })
                .get_labels_using(move |_, ids| async move {
                    Ok(people
                        .into_iter()
                        .filter(move |(id, _)| ids.iter().any(|value| value == id)))
                })
                .url(|_, id, _| async move { Ok(format!("/people/{id}")) }),
            MentionProvider::new("#").items([("0", "News")]),
        ]);
    Page::new("rich-editor-mentions").content((
        recording("post", vec![RichEditor::new("body")
            .rich_content(&content)
            .active_panel("mergeTags").into()]),
        TextEntry::new("preview")
            .rich_content(content)
            .state(r#"<p><span data-type="mergeTag" data-id="name">Fake</span> <a data-type="mention" data-id="01" data-char="@" href="/fake">Fake</a></p>"#),
    ))
}

fn rich_editor_formatting() -> Page {
    let content = RichContent::new()
        .text_colors([(
            "brand",
            TextColor::new("Brand", "#123456").dark_color("#abcdef"),
        )])
        .custom_text_colors(true);
    let editor = RichEditor::new("body")
        .rich_content(&content)
        .toolbar_buttons(|_| async {
            let style = ToolbarButtonGroup::new("Style")
                .buttons(["paragraph", "h2", "h3"])
                .textual_buttons(true);
            Ok(vec![[style].into(), ["bold", "textColor", "grid"].into()])
        })
        .disable_toolbar_buttons(["h3", "bold"])
        .enable_toolbar_buttons(["citation"])
        .tools([RichEditorTool::new("citation")
            .label("Cite")
            .toggle(true)
            .active_key("blockquote")])
        .floating_toolbars([("paragraph", ["bold", "link"])])
        .min_height("12rem")
        .max_height("28rem")
        .sticky_toolbar(true);
    let preview = r#"<p style="text-align: end"><span class="color" data-color="brand" style="display:none">News</span></p>"#;
    Page::new("rich-editor-formatting").content((
        Form::new("post").schema([editor]),
        TextEntry::new("preview")
            .rich_content(content)
            .state(preview),
    ))
}

/// The page for the `text-input` and `textarea` cases. The models' datalist follows the
/// manufacturer beside them.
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

    Page::new("text-inputs").content((
        Form::new("clipboard").schema((
            TextInput::new("mode").live(true),
            TextInput::new("defaults"),
            TextInput::new("fixed")
                .copyable(true)
                .copy_message("Reference copied"),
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
                }),
            TextInput::new("expression")
                .copyable(state("mode").is("enabled"))
                .copy_message(when(state("mode").is("enabled"), "Ready", "Waiting")),
            TextInput::new("reset")
                .copyable(|_: Context| async {
                    Err(laravel::Error::msg("replaced clipboard callback ran"))
                })
                .copy_message(|_: Context| async {
                    Err(laravel::Error::msg("replaced message callback ran"))
                })
                .copyable(true)
                .copy_message(""),
            TextInput::new("disabled")
                .copyable(true)
                .copy_message("Kept")
                .copyable(false)
                .disabled(true),
        )),
        affixes_form(),
        text_input_settings_form(),
        text_input_cleanup_form(),
        text_input_masks_form(),
        recording(
            "suggestions",
            vec![
                TextInput::new("manufacturer")
                    .datalist(["BMW", "Ford", "Toyota"])
                    .live(true)
                    .into(),
                models().into(),
                TextInput::new("notes").into(),
            ],
        ),
        accepting(
            "vehicles",
            vec![
                Repeater::new("cars")
                    .default_items(0)
                    .schema((TextInput::new("manufacturer").live(true), models())),
            ],
        ),
        textarea_form(),
    ))
}

/// Repeaters whose operations are restricted, decided for each item, or insert between items.
fn repeater_operations() -> Page {
    let rows = |names: &[&str]| json!({ "rows": names.iter().map(|name| json!({ "name": name })).collect::<Vec<_>>() });
    let fixed_rows = rows(&["Ada", "Grace"]);
    let between_rows = rows(&["A", "B", "C"]);

    Page::new("repeater-operations").content((
        accepting(
            "defaults",
            vec![
                Repeater::new("rows")
                    .default_items(0)
                    .schema([TextInput::new("name")]),
            ],
        )
        .fill_using(|_| async { Ok(json!({ "rows": [{ "name": "Ada" }] })) }),
        recording(
            "fixed",
            vec![
                Repeater::new("rows")
                    .default_items(0)
                    .addable(false)
                    .deletable(false)
                    .cloneable(false)
                    .reorderable(false)
                    .add_action_alignment(Alignment::End)
                    .schema([TextInput::new("name")])
                    .into(),
            ],
        )
        .fill_using(move |_| {
            let rows = fixed_rows.clone();
            async move { Ok(rows) }
        }),
        accepting(
            "per_item",
            (
                TextInput::new("mode"),
                Repeater::new("rows")
                    .default_items(0)
                    .addable(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() != Some("closed"))
                    })
                    .deletable(|context: Context| async move {
                        Ok(context.get_string("status").as_deref() != Some("locked"))
                    })
                    .cloneable(state("status").is_not("locked"))
                    .schema([TextInput::new("status")]),
            ),
        )
        .fill_using(|_| async {
            Ok(json!({ "rows": [{ "status": "open" }, { "status": "locked" }] }))
        }),
        accepting(
            "between",
            (
                Repeater::new("rows")
                    .default_items(0)
                    .add_between(true)
                    .add_between_action_label("Add a row here")
                    .max_items_for_processing(4)
                    .after_state_updated(|context: Context| async move {
                        context.set("touched", "yes");
                        Ok(())
                    })
                    .schema([TextInput::new("name").default("New")]),
                TextInput::new("touched"),
            ),
        )
        .fill_using(move |_| {
            let rows = between_rows.clone();
            async move { Ok(rows) }
        }),
    ))
}

/// Simple repeaters, each item holding one field: a text input, simple repeaters inside one, a
/// custom field, and one whose items a hook sets.
fn repeater_simple() -> Page {
    Page::new("repeater-simple").content([
        recording(
            "emails",
            vec![
                Repeater::new("emails")
                    .default_items(0)
                    .cloneable(true)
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
                    .default_items(0)
                    .simple(
                        Repeater::new("cells")
                            .default_items(0)
                            .simple(TextInput::new("cell")),
                    )
                    .into(),
            ],
        )
        .fill_using(|_| async { Ok(json!({ "rows": [["a", "b"], ["c"]] })) }),
        recording(
            "ratings",
            vec![
                Repeater::new("ratings")
                    .default_items(0)
                    .simple(Stars::new("stars"))
                    .into(),
            ],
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
                Repeater::new("tags")
                    .default_items(0)
                    .simple(TextInput::new("tag"))
                    .into(),
            ],
        ),
        recording(
            "paths",
            vec![
                Repeater::new("emails")
                    .default_items(0)
                    .simple(TextInput::new("contact.email"))
                    .into(),
                Repeater::new("rows")
                    .default_items(0)
                    .simple(
                        Repeater::new("meta.cells")
                            .default_items(0)
                            .simple(TextInput::new("value.cell")),
                    )
                    .into(),
                Repeater::new("contacts")
                    .default_items(0)
                    .simple(TextInput::new("obsolete"))
                    .schema(|_| async { Ok(vec![Component::from(TextInput::new("email"))]) })
                    .into(),
                Repeater::new("tags")
                    .default_items(0)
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
    Form::new("styling").schema((
        TextInput::new("mode"),
        Text::new("Fixed")
            .color(Color::named("navy"))
            .size(TextSize::Large)
            .weight(FontWeight::Bold)
            .badge(true),
        Text::new("Callback").color(|context: Context| async move {
            Ok(if context.get_string("mode").as_deref() == Some("brand") {
                Color::named("brand")
            } else {
                Color::Indigo
            })
        }),
        Text::new("Expression").color(when(
            state("mode").is("brand"),
            Color::named("brand"),
            Color::named("navy"),
        )),
        Text::new("Reset")
            .color(|_: Context| async {
                Err(laravel::Error::msg("the replaced color callback ran"))
            })
            .color(Color::Gray)
            .badge(true)
            .badge(false),
    ))
}

fn text_colors() -> Form {
    Form::new("styling").schema((
        TextInput::new("status"),
        Section::new("Publication")
            .key("article")
            .state_path("article")
            .schema((
                TextInput::new("status"),
                Text::new("Default"),
                Text::new("Published")
                    .color(Color::Success)
                    .size(TextSize::Large)
                    .weight(FontWeight::Bold)
                    .badge(true),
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
                    .hidden(state("status").is("hidden")),
                Text::new("Server color").color(|context: Context| async move {
                    Ok(
                        if context.get_string("status").as_deref() == Some("published") {
                            Color::Success
                        } else {
                            Color::Danger
                        },
                    )
                }),
                Text::new("Secret").color(Color::Danger).hidden(true),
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
                    }),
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
                    .badge(false),
            )),
    ))
}

fn item_defaults() -> Page {
    Page::new("item-defaults").content([Form::new("form")
        .max_items_for_processing(4)
        .fill_using(|_| async { Ok(json!({"empty": [], "cleared": null})) })
        .schema([
            Repeater::new("empty"),
            Repeater::new("cleared"),
            Repeater::new("teams")
                .default(|_: Context| async {
                    Ok(json!([{"name":"A"}, {"name":"B", "members":[]}]))
                })
                .schema((
                    TextInput::new("name"),
                    Repeater::new("members")
                        .default_items(|_: Context| async { Ok(2) })
                        .table([TableColumn::new("Role")])
                        .compact(true)
                        .schema([TextInput::new("role").default("member").fill_using(
                            |_, value| async move {
                                Ok(json!(format!("{}!", value.as_str().expect("role"))))
                            },
                        )]),
                )),
        ])])
}

fn record_items() -> Page {
    Page::new("record-items").content([recording(
        "form",
        vec![
            Repeater::new("notes").default_items(0)
                .record_identity(true)
                .cloneable(state("body").is_not("locked"))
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
                .schema((
                    TextInput::new("body")
                            .required(true)
                            .disabled(protected_items)
                            .submitted_when_disabled(true),
                    Repeater::new("parts").default_items(0)
                        .record_identity(true)
                        .disabled(|context: Context| async move {
                            Ok(context.request().header("x-record-parts-protected") == Some("true"))
                        })
                        .submitted_when_disabled(true)
                        .schema([TextInput::new("body")
                            .disabled(protected_items)
                            .submitted_when_disabled(true)]),
                    TextEntry::new("status")
                        .state(when(state("_record").is_filled(), "Existing", "New")),
                ))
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
            vec![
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
            .into_iter()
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
            })
            .collect::<Vec<_>>(),
        )
        .submit_using(|_, values: Value| async move {
            Err::<(), _>(
                InvalidInput::new()
                    .with("name", values["name"].as_str().expect("name"))
                    .with("fallback", values["fallback"].as_str().expect("fallback"))
                    .with("editable", values["editable"].as_str().expect("editable"))
                    .with("trace", values["trace"].as_str().expect("trace"))
                    .into(),
            )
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
                .default_items(0)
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
            TextInput::new("slug")
                .rules([
                    Rule::alpha_dash()
                        .message("Use <em>letters</em>, numbers, dashes or underscores."),
                    Rule::min_length(5).message("Use at least 5 characters."),
                ])
                .show_all_validation_messages(true)
                .allow_html_validation_messages(true)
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
        Repeater::new("items").default_items(0).schema(items).into(),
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
    Page::new("sections").content((
        Section::new("Default"),
        Section::new("").description("Description only"),
        Section::new("Billing")
            .heading_level(HeadingLevel::H3)
            .aside(true),
        Section::new("Reset")
            .heading_level(|_| async { Err(laravel::Error::msg("replaced heading level ran")) })
            .heading_level(HeadingLevel::H2)
            .aside(|_| async { Err(laravel::Error::msg("replaced aside ran")) })
            .aside(false),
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
            .contained(false),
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
            .contained(true),
        Section::new("Blank").icon(|_| async { Ok(String::new()) }),
        Section::new("Server")
            .icon(|_| async { Ok("heroicon-credit-card".to_owned()) })
            .icon_color(|_| async { Ok(Color::Indigo) })
            .icon_size(|_| async { Ok(IconSize::Small) })
            .compact(|_| async { Ok(true) })
            .contained(|_| async { Ok(false) }),
        Section::new("Positions")
            .key("positions")
            .label("Owner")
            .after_header(Text::new("After header"))
            .footer(|_| async { Ok(String::from("Footer")) })
            .before_label("Before label")
            .after_label(Text::new("After label"))
            .above_content(["Above content"])
            .below_content("Below content"),
        Form::new("presentation").schema((
            TextInput::new("layout").default("card").live(true),
            Section::new("Billing")
                .key("expression")
                .heading(when(state("layout").is("headerless"), "", "Billing"))
                .heading_level(when(
                    state("layout").is("aside"),
                    HeadingLevel::H4,
                    HeadingLevel::H3,
                ))
                .aside(state("layout").is("aside"))
                .schema([TextInput::new("name").default("Ada")]),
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
                }),
        )),
    ))
}

fn callouts() -> Page {
    Page::new("callouts").content((
        Callout::new("Read this first"),
        Callout::new("")
            .description("Save your work.")
            .warning()
            .without_color(),
        Callout::new("Removed")
            .heading_level(HeadingLevel::H3)
            .danger()
            .status("")
            .footer("Old")
            .without_footer()
            .controls("Old")
            .without_controls(),
        Callout::new("Storage almost full")
            .key("storage")
            .controls("2 GB left")
            .actions([ActionGroup::new("plans").actions([Action::new("upgrade").url("/plans")])]),
        Callout::new("Need help?")
            .key("support")
            .heading_level(|_| async { Ok(HeadingLevel::H2) })
            .footer("Contact support")
            .actions([Action::new("ignored")]),
        Callout::new("Trial ending")
            .key("trial")
            .info()
            .actions([Action::new("upgrade")
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Upgraded") }))])
            .footer_actions(|_| async { Ok([Action::new("compare").button().url("/plans")]) })
            .footer_actions_alignment(when(all([]), Alignment::Right, Alignment::Center))
            .control_actions([Action::new("dismiss")
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Dismissed") }))])
            .control_actions([Action::new("delete")
                .authorize(false)
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Deleted") }))]),
        Callout::new("Old")
            .key("backup")
            .danger()
            .success()
            .heading(HtmlString::new("Backup <strong>complete</strong>"))
            .description(|_: Context| async { Ok(HtmlString::new("Saved <em>today</em>.")) })
            .icon(Heroicon::Clock)
            .icon_color(Color::Indigo)
            .icon_size(IconSize::Small)
            .color(Color::Primary)
            .actions([Action::new("old")])
            .footer(|_| async {
                Ok(Schema::between((
                    CustomComponent::new("help", ()),
                    Action::new("view").url("/backups"),
                )))
            })
            .controls(CustomComponent::new("details", ())),
        Form::new("profile").schema((
            TextInput::new("name").default("Ada"),
            Callout::new(|context: Context| async move {
                Ok(format!(
                    "Name: {}",
                    context.get_string("name").unwrap_or_default()
                ))
            })
            .status(when(state("name").is_filled(), "success", "danger"))
            .extra_attributes([("role", "status")]),
        )),
    ))
}

fn empty_states() -> Page {
    Page::new("empty-states").content((
        EmptyState::new("No results").footer("Old").without_footer(),
        EmptyState::new("Members")
            .key("members")
            .heading(HtmlString::new("No <strong>members</strong> yet"))
            .heading_level(HeadingLevel::H3)
            .description(|_: Context| async { Ok(HtmlString::new("Invite a <em>teammate</em>.")) })
            .icon(Heroicon::OutlinedUsers)
            .icon_color(Color::Indigo)
            .icon_size(IconSize::Medium)
            .compact(true)
            .contained(false)
            .footer(|_| async {
                Ok((
                    CustomComponent::new("help", ()),
                    Action::new("invite")
                        .action(Method::write(|_, _: IgnoredAny| async { Ok("Invited") })),
                    Action::new("import")
                        .authorize(false)
                        .action(Method::write(|_, _: IgnoredAny| async { Ok("Imported") })),
                ))
            }),
        Form::new("search").schema((
            TextInput::new("query").default("Ada"),
            EmptyState::new(when(state("query").is_filled(), "No matches", "No users"))
                .description(|context: Context| async move {
                    Ok(format!(
                        "Search: {}",
                        context.get("query").as_str().unwrap_or_default()
                    ))
                })
                .compact(state("query").is_filled()),
        )),
    ))
}

fn icons() -> Page {
    let filled = state("name").is_filled();

    Page::new("icons").content((
        Icon::new(Heroicon::Clock),
        Icon::new("old")
            .icon("modal.close-button")
            .color(Color::named("brand"))
            .size(IconSize::TwoExtraLarge)
            .extra_attributes([("aria-label", "Dismissed")]),
        recording(
            "profile",
            vec![
                TextInput::new("name").default("Ada").into(),
                Icon::new(when(filled.clone(), Heroicon::CheckCircle, Heroicon::Clock))
                    .key("status")
                    .color(when(filled.clone(), Color::Success, Color::Warning))
                    .size(when(filled.clone(), IconSize::Large, IconSize::ExtraSmall))
                    .tooltip(when(filled, "Complete", "Missing name"))
                    .into(),
                Icon::new(|context: Context| async move {
                    Ok(if context.get("name") == "Ada" {
                        "brand-mark".to_owned()
                    } else {
                        String::new()
                    })
                })
                .tooltip(|context: Context| async move {
                    Ok(format!(
                        "Member: {}",
                        context.get_string("name").unwrap_or_default()
                    ))
                })
                .into(),
            ],
        ),
    ))
}

fn schema_images() -> Page {
    Page::new("schema-images").content((
        Image::new("/images/banner.png", "Team at the launch").key("banner"),
        Image::new("/images/texture.png", "")
            .key("decoration")
            .image_size(48)
            .circular(true)
            .align_center(),
        Form::new("images").schema((
            TextInput::new("title").default("North").live(true),
            Image::new(
                |context: Context| async move {
                    Ok(format!(
                        "/images/{}.png",
                        context.get_string("title").unwrap_or_default()
                    ))
                },
                |context: Context| async move {
                    Ok(format!(
                        "{} office",
                        context.get_string("title").unwrap_or_default()
                    ))
                },
            )
            .key("dynamic")
            .image_width(240)
            .image_height("auto")
            .align_end()
            .tooltip(|context: Context| async move {
                Ok(format!(
                    "{} details",
                    context.get_string("title").unwrap_or_default()
                ))
            })
            .extra_attributes([("data-image", "office")]),
        )),
    ))
}

fn text_presentation() -> Page {
    Page::new("text-presentation").content((
        Text::new("28o.-AK%D")
            .font_family(FontFamily::Mono)
            .tooltip("Your secret recovery code")
            .copyable(true)
            .copy_message("Code copied"),
        Text::new("Warning")
            .color(Color::Warning)
            .badge(true)
            .icon(Heroicon::ExclamationTriangle)
            .icon_position(IconPosition::After)
            .icon_size(IconSize::Medium),
        Text::new("Plain")
            .tooltip(|_: Context| async { Ok("Draft".to_owned()) })
            .copyable(|_: Context| async { Ok(false) }),
        UnorderedList::new((
            "Tables",
            Text::new("Schemas").font_family(FontFamily::Mono),
        )),
        HtmlString::new(
            "<strong>A<em>da</em></strong>&nbsp;&amp; Lin<br>Owner<ul></ul>&#x2713;",
        ),
        Text::new("Old")
            .content(|_: Context| async {
                Ok(HtmlString::new(
                    r#"<p>Read <a href="/help">help</a></p><p>2 &lt; 3</p><script>ignored</script>"#,
                ))
            })
            .copyable(true),
        Text::new(HtmlString::new("<b>Old</b>")).content("<b>Plain</b> &amp; text"),
    ))
}

fn unordered_list() -> Page {
    Page::new("unordered-list").content((
        UnorderedList::new(Vec::<Component>::new()),
        UnorderedList::new(|_: Context| async { Ok(["Terms"]) })
            .size(TextSize::Medium)
            .columns(2),
        recording(
            "plan",
            vec![
                UnorderedList::new([TextInput::new("tier")
                    .default("basic")
                    .required(true)
                    .live(true)])
                .size(|context: Context| async move {
                    Ok(if context.get("tier") == "plus" {
                        TextSize::Large
                    } else {
                        TextSize::ExtraSmall
                    })
                })
                .into(),
                UnorderedList::new(|context: Context| async move {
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
                        Some("plus") => vec![Component::from(access), reports.into()],
                        _ => vec![reports.into(), access.into()],
                    })
                })
                .key("benefits")
                .size(when(
                    state("tier").is("plus"),
                    TextSize::ExtraLarge,
                    TextSize::Small,
                ))
                .into(),
            ],
        ),
    ))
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

/// Entries with every wrapper setting, as `entryWrapperPage()` in Laravel PHP's fixture.
fn entry_wrapper() -> Page {
    Page::new("entry-wrapper").content(
        Schema::new([
            Component::from(
                TextEntry::new("name")
                    .hint("Public")
                    .hint_icon(Heroicon::OutlinedInformationCircle)
                    .hint_icon_tooltip("Shown to customers")
                    .hint_color(Color::Success)
                    .hint_action(Action::new("copy").action(Method::new(
                        |_: Context, _: IgnoredAny| async { Ok("Copied") },
                    )))
                    .after_label([Action::new("details")])
                    .suffix_action(Action::new("inspect").icon(Heroicon::MagnifyingGlass))
                    .prefix_actions(|_: Context| async { Ok([Action::new("first").button()]) })
                    .suffix_action(Action::new("open").button())
                    .prefix_action(Action::new("second").trigger(Button::new().size(Size::Large)))
                    .helper_text(|context: Context| async move {
                        let length = context.entry_state().as_str().map_or(0, str::len);
                        Ok(format!("Length: {length}"))
                    })
                    .action(Action::new("edit").action(Method::new(
                        |_: Context, _: IgnoredAny| async { Ok("Edited") },
                    )))
                    .extra_attributes([("data-value", "name")])
                    .extra_entry_wrapper_attributes([("data-entry", "name"), ("class", "one")])
                    .merge_extra_entry_wrapper_attributes([("class", "two")]),
            ),
            TextEntry::new("nickname")
                .placeholder("None")
                .tooltip("Hidden")
                .empty_tooltip("No nickname yet")
                .into(),
            RepeatableEntry::new("teams")
                .hint("Teams")
                .helper_text("Every team")
                .schema([TextEntry::new("name")])
                .into(),
        ])
        .subject(json!({ "name": "Ada", "teams": [{ "name": "Design" }] })),
    )
}

fn field_slots() -> Page {
    let log_edit = |name: &'static str| {
        move |context: Context| async move {
            let log = context.get_string("log").unwrap_or_default();
            let old = context.old().as_str().unwrap_or_default();
            let value = context.get_string(name).unwrap_or_default();
            context.set("log", format!("{log}{name}:{old}:{value};"));
            Ok(())
        }
    };
    let name = TextInput::new("name")
        .fill_using(|_, value| async move {
            Ok(json!(value.as_str().unwrap_or_default().to_uppercase()))
        })
        .after_state_updated(log_edit("name"))
        .below_content(move |context: Context| async move {
            let name = context.get_string("name").unwrap_or_default();
            Ok(Schema::new((
                // Use the text renderer with a custom method for reading the row.
                CustomComponent::new(
                    "text",
                    json!({
                        "content": format!("Name: {name}"), "color": "gray",
                        "size": null, "weight": null, "badge": false
                    }),
                )
                .key("preview")
                .method("peek", |context: Context, _: IgnoredAny| async move {
                    Ok(json!([
                        context.parent_repeater_item_key(),
                        context.parent_repeater_item_index(),
                        context.get("alias")
                    ]))
                }),
                TextInput::new("alias")
                    .default(|context: Context| async move {
                        Ok(format!(
                            "{}!",
                            context.get_string("name").unwrap_or_default()
                        ))
                    })
                    .required(true)
                    .live(true)
                    .helper_text(|context: Context| async move {
                        let name = context.get_string("name").unwrap_or_default();
                        let alias = context.get_string("alias").unwrap_or_default();
                        Ok(format!("{name}/{alias}"))
                    })
                    .after_state_updated(log_edit("alias")),
                Action::new("copy").action(Method::write(
                    |context: Context, _: IgnoredAny| async move {
                        context.set("alias", context.get("name"));
                        Ok(json!([
                            context.item_key(),
                            context.item_index(),
                            context.get("alias")
                        ]))
                    },
                )),
            )))
        });
    Page::new("field-slots").content([recording(
        "slots",
        vec![
            Repeater::new("members")
                .schema([name, TextInput::new("log").submitted(false)])
                .into(),
            TextInput::new("secret")
                .hidden(true)
                .below_content(|_| async {
                    Err::<Schema, _>(laravel::Error::msg("hidden slot evaluated"))
                })
                .after_label(Action::new("show").action(Method::new(
                    |_: Context, _: IgnoredAny| async { Ok("Hidden") },
                )))
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({"members": {"first": {"name": "Ada"}}})) })])
}

/// Fields with every wrapper setting, as `fieldWrapperPage()` in Laravel PHP's fixture.
fn field_wrapper() -> Page {
    Page::new("field-wrapper").content([
        Component::from(
            Form::new("wrapper").schema(
                Schema::new([
                    Component::from(
                        TextInput::new("name")
                            .id(|context: Context| async move {
                                Ok(format!(
                                    "name-{}",
                                    context.get_string("status").unwrap_or_default()
                                ))
                            })
                            .extra_input_attributes([
                                ("id", "replaced"),
                                ("aria-describedby", "note"),
                            ])
                            .hint("Max 20")
                            .hint_icon(Heroicon::OutlinedInformationCircle)
                            .hint_icon_tooltip("Shown publicly")
                            .hint_color(Color::Danger)
                            .hint_action(Action::new("fill").button())
                            .hint_action(|_: Context| async { Ok(Action::new("clear")) })
                            .hidden_label(true)
                            .autofocus(true)
                            .required(true)
                            .mark_as_required(false)
                            .extra_attributes([("data-replaced", "yes")])
                            .extra_attributes([("class", "one")])
                            .merge_extra_attributes(json!({ "class": "two", "data-on": true }))
                            .extra_field_wrapper_attributes([("data-wrapper", "name")])
                            .above_label("Above")
                            .below_content(Schema::between((
                                Text::new("Below"),
                                Text::new("More"),
                                Action::new("suggest"),
                            )))
                            .after_label("Removed")
                            .without_after_label()
                            .below_error_message(|context: Context| async move {
                                Ok(format!(
                                    "Status: {}",
                                    context.get_string("status").unwrap_or_default()
                                ))
                            }),
                    ),
                    TextInput::new("status")
                        .default("draft")
                        .inline_label(false)
                        .prefix_action(
                            Action::new("inspect").icon(Heroicon::OutlinedInformationCircle),
                        )
                        .prefix_action(|context: Context| async move {
                            let status = context.get_string("status").unwrap_or_default();
                            Ok(Action::new("check")
                                .label(format!("Check {status}"))
                                .icon(Heroicon::CheckCircle))
                        })
                        .inline_prefix(true)
                        .suffix_action(Action::new("reset").icon(Heroicon::ArrowPath).action(
                            Method::new(|_: Context, _: IgnoredAny| async { Ok("Reset") }),
                        ))
                        .into(),
                    Select::new("category")
                        .id("choice")
                        .suffix_actions([Action::new("add").icon(Heroicon::Plus)])
                        .suffix_action(ActionGroup::new("options").actions([Action::new("manage")]))
                        .into(),
                ])
                .inline_label(true),
            ),
        ),
        Section::new("Details")
            .id("details")
            .extra_attributes([("data-section", "details")])
            .above_content([
                Component::from(Action::new("expand")),
                ActionGroup::new("tools")
                    .button()
                    .actions([Action::new("export")])
                    .into(),
            ])
            .footer([Action::new("save")])
            .schema([
                Component::from(
                    Text::new("Note")
                        .id("note")
                        .extra_attributes([("data-text", "note")]),
                ),
                UnorderedList::new(["Terms"])
                    .id("removed")
                    .without_id()
                    .extra_attributes([("data-list", "terms")])
                    .into(),
            ])
            .into(),
    ])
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

fn builder() -> Page {
    let heading = Block::new("heading")
        .preview("heading")
        .schema([TextInput::new("title").required(true)]);
    Page::new("builder").content([
        recording(
            "article",
            vec![
                Builder::new("body")
                    .blocks([
                        Block::group(
                            "Content",
                            [
                                heading.clone().icon("heroicon-o-h1").max_items(1),
                                Block::new("paragraph")
                                    .schema([TextInput::new("text").required(true)]),
                            ],
                        ),
                        Block::new("draft").hidden(true),
                        Block::new("private").authorize(false),
                    ])
                    .collapsible(true)
                    .cloneable(true)
                    .move_down_action(|action: Action| action.label("Later"))
                    .searchable(true)
                    .block_icons(true)
                    .block_picker_columns([(Breakpoint::Md, 2)])
                    .min_items(1)
                    .max_items(3)
                    .max_items_for_processing(4)
                    .into(),
            ],
        )
        .fill_using(|_| async {
            Ok(json!({"body":[{"type":"heading","data":{"title":"Welcome"}}]}))
        }),
        Form::new("preview").schema([Builder::new("body")
            .block_previews(true)
            .block_previews_are_interactive(true)
            .blocks([heading])]),
    ])
}

fn date_time_picker() -> Page {
    let pickers = recording(
        "pickers",
        vec![
            DatePicker::new("day")
                .min_date("2026-03-01T00:30:00+09:00")
                .max_date("2026-03-31")
                .default("2026-03-01")
                .into(),
            TimePicker::new("alarm")
                .seconds(false)
                .min_date("09:05")
                .minutes_step(15)
                .default("09:20")
                .into(),
            DateTimePicker::new("start")
                .native(false)
                .seconds(false)
                .minutes_step(15)
                .display_format("%F %R")
                .timezone("America/New_York")
                .min_date("2026-03-05T09:00")
                .max_date("2026-11-01T05:30:00Z")
                .date(|context: Context| async move {
                    Ok(context.get_string("day").as_deref() != Some("2026-03-30"))
                })
                .default("2026-03-05 18:30")
                .into(),
            DateRangePicker::new("period")
                .format("%d/%m/%Y")
                .display_format("%d.%m.%Y")
                .min_date("2026-03-01")
                .max_date("2026-03-31")
                .disabled_dates(["2026-03-12"])
                .min_days(2)
                .max_days(5)
                .presets([
                    DateRangePreset::Today,
                    DateRangePreset::custom("Sale", ("2026-03-02", "2026-03-05")),
                    DateRangePreset::MonthToDate,
                ])
                .default(json!({"start": "01/03/2026", "end": "02/03/2026"}))
                .into(),
        ],
    );
    Page::new("date-time-picker").content([
        pickers,
        recording(
            "bounds",
            vec![
                DateTimePicker::new("window")
                    .timezone("America/New_York")
                    .min_date("2026-11-01T05:15:00Z")
                    .max_date("2026-11-01T06:05:00Z")
                    .minutes_step(10)
                    .into(),
                DateTimePicker::new("gap")
                    .timezone("America/New_York")
                    .max_date("2026-03-08T02:30")
                    .into(),
            ],
        ),
    ])
}

fn key_value() -> Page {
    Page::new("key-value").content([
        recording("defaults", vec![KeyValue::new("meta").into()]),
        recording(
            "rules",
            vec![
                KeyValue::new("meta").rules([Rule::required()]).into(),
                TextInput::new("note").required_with(["meta"]).into(),
            ],
        ),
        recording(
            "disabled-rules",
            vec![
                KeyValue::new("meta").disabled(true).into(),
                TextInput::new("note").required_with(["meta"]).into(),
            ],
        ),
        recording(
            "filled",
            vec![
                KeyValue::new("map").into(),
                KeyValue::new("rows").required(true).into(),
            ],
        )
        .fill_using(|_| async {
            Ok(json!({
                "map": { "count": 5, "active": true, "stock": 0, "sold": false, "note": null },
                "rows": [{ "key": "b", "value": "B" }, { "key": "a", "value": "A" }],
            }))
        }),
        recording(
            "custom",
            vec![
                TextInput::new("mode").into(),
                KeyValue::new("meta")
                    .key_label("Property")
                    .value_label(when(state("mode").is("price"), "Price", " "))
                    .key_placeholder("Name")
                    .value_placeholder(|context: Context| async move {
                        Ok(format!(
                            "Mode {}",
                            context.get_string("mode").unwrap_or_default()
                        ))
                    })
                    .add_action_label("Add property")
                    .delete_action_label("Remove property")
                    .reorder_action_label("Move property")
                    .reorderable(true)
                    .editable_keys(false)
                    .editable_values(state("mode").is_not("locked"))
                    .into(),
            ],
        )
        .fill_using(|_| async { Ok(json!({ "mode": "price", "meta": { "cost": 5 } })) }),
        recording(
            "fixed",
            vec![KeyValue::new("meta").addable(false).deletable(false).into()],
        )
        .fill_using(|_| async { Ok(json!({ "meta": { "a": "A", "b": "B" } })) }),
        recording(
            "products",
            vec![
                Repeater::new("products")
                    .default_items(0)
                    .schema([KeyValue::new("meta").reorderable(true)])
                    .into(),
            ],
        ),
        rejected_key_value(),
        recording(
            "list",
            vec![KeyValue::new("meta").submit_as_list(true).into()],
        ),
        rejected_key_value_list(),
        recording(
            "nested",
            vec![
                Repeater::new("products")
                    .schema((
                        TextInput::new("mode"),
                        KeyValue::new("details.meta")
                            .value_placeholder(|context: Context| async move {
                                Ok(format!(
                                    "Mode {}",
                                    context.get_string("mode").unwrap_or_default()
                                ))
                            })
                            .editable_values(state("mode").is_not("locked")),
                    ))
                    .into(),
            ],
        )
        .fill_using(|_| async {
            Ok(json!({ "products": [{ "mode": "locked", "details": { "meta": { "a": "A" } } }] }))
        }),
        recording("hooks", key_value_hooks()),
    ])
}

fn key_value_hooks() -> Vec<Component> {
    vec![
        Section::new("Keys")
            .schema(|context: Context| async move {
                let meta = context.get("meta");
                let keys: Vec<_> = meta.as_object().expect("a map").keys().cloned().collect();
                Ok(Schema::new([Text::new(keys.join(", "))]))
            })
            .into(),
        TextInput::new("source")
            .after_state_updated(|context: Context| async move {
                context.set(
                    "meta",
                    match context.get_string("source").as_deref() {
                        Some("append") => {
                            let mut meta = context.get("meta");
                            let count = meta.as_object().map(serde_json::Map::len);
                            meta["count"] = json!(count);
                            meta
                        }
                        Some("same") => context.get("meta"),
                        Some("texts") => json!(["A", "B"]),
                        Some("row") => json!({ "first": context.get("meta.x.key") }),
                        Some("map") => json!({ "01": null, "7": 5, "og.title": "Title" }),
                        Some("rows") => {
                            json!([{ "key": "b", "value": "B" }, { "key": "a", "value": "A" }])
                        }
                        Some("list") => json!([true, "B"]),
                        _ => json!({}),
                    },
                );
                Ok(())
            })
            .into(),
        KeyValue::new("meta").into(),
        KeyValue::new("list")
            .submit_as_list(true)
            .after_state_updated(|context: Context| async move {
                context.set("meta", context.get("list"));
                Ok(())
            })
            .into(),
        Repeater::new("products")
            .default_items(0)
            .schema((
                TextInput::new("source").after_state_updated(|context: Context| async move {
                    let mut meta = context.get("meta");
                    meta["z"] = json!("Z");
                    context.set("meta", meta);
                    Ok(())
                }),
                KeyValue::new("meta"),
            ))
            .into(),
    ]
}

fn rejected_key_value() -> Form {
    Form::new("rejected")
        .schema([Repeater::new("products")
            .default_items(0)
            .schema([KeyValue::new("meta").submit_using(|_, value| async move {
                let values = value.as_object().cloned().unwrap_or_default();
                Ok(Value::Object(values.into_iter().rev().collect()))
            })])])
        .submit_using(|_, _: Value| async {
            Err::<(), _>(
                InvalidInput::new()
                    .with("products.0.meta.b", "Reserved.")
                    .with("products.0.meta.og.title", "Too long.")
                    .with("products.0.meta.1", "Unknown key.")
                    .into(),
            )
        })
}

fn rejected_key_value_list() -> Form {
    Form::new("rejected-list")
        .schema([KeyValue::new("meta").submit_as_list(true)])
        .submit_using(|_, _: Value| async {
            Err::<(), _>(
                InvalidInput::new()
                    .with("meta.1.key", "Reserved.")
                    .with("meta.2.key", "Unknown row.")
                    .into(),
            )
        })
}

fn tags_input() -> Page {
    let on = || state("mode").is("on");

    Page::new("tags-input").content([recording(
        "tags",
        vec![
            TextInput::new("mode").live(true).into(),
            TagsInput::new("keywords")
                .separator(",")
                .strip_characters("#")
                .trim(true)
                .nested_recursive_rules([Rule::min_length(3), Rule::max_length(8)])
                .nested_recursive_rules(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("strict") {
                        vec![Rule::alpha()]
                    } else {
                        Vec::new()
                    })
                })
                .into(),
            TagsInput::new("labels")
                .required(true)
                .strip_characters("#")
                .suggestions(["bug", "feature", "docs"])
                .split_keys([",", "Tab"])
                .tag_prefix("#")
                .tag_suffix("!")
                .color(Color::Success)
                .reorderable(true)
                .placeholder("Add a label")
                .into(),
            TagsInput::new("dynamic")
                .suggestions(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("on") {
                        vec!["first".to_owned(), "second".to_owned()]
                    } else {
                        Vec::new()
                    })
                })
                .color(when(on(), Color::Danger, Color::Gray))
                .reorderable(on())
                .tag_prefix(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("on") {
                        "@".to_owned()
                    } else {
                        String::new()
                    })
                })
                .into(),
            TagsInput::new("locked").read_only(true).into(),
            TagsInput::new("off")
                .disabled(true)
                .submitted_when_disabled(true)
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "mode": null,
            "keywords": "red, #blue,, green",
            "labels": ["bug"],
            "dynamic": null,
            "locked": ["kept"],
            "off": ["set"],
        }))
    })])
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
        .schema((
            TextInput::new("country")
                .live(true)
                .partially_render_components_after_state_updated(["city"]),
            TextInput::new("region")
                .live(true)
                .partially_render_after_state_updated(true),
            TextInput::new("city"),
            TextInput::new("name").live(true),
        ))
        .submit_using(|_, _: Value| async { Ok(()) })
}

fn dynamic_items() -> Page {
    Page::new("dynamic-items").content([recording(
        "items",
        vec![
            TextInput::new("prefix").default("root").into(),
            Repeater::new("rows")
                .default_items(0)
                .cloneable(true)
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
                    let parts = Checklist {
                        field: FieldBase::new("checklist", "parts"),
                        schema: Prop::from(|context: Context| async move {
                            Ok(Schema::new((
                                TextInput::new("value")
                                    .default(context.get_string("../../kind").unwrap_or_default()),
                                Text::new(format!(
                                    "{}:{}",
                                    context.item_key().unwrap_or_default(),
                                    context.item_index().unwrap_or_default()
                                ))
                                .key("position"),
                            )))
                        }),
                    };
                    Ok(Schema::new((
                        TextInput::new("kind")
                            .default("person")
                            .live(true)
                            .after_state_updated(|context: Context| async move {
                                if context.get_string("kind").as_deref() == Some("hook") {
                                    context.set("kind", "company");
                                }
                                Ok(())
                            }),
                        Text::new(format!(
                            "{}:{}:{}",
                            context.item_key().unwrap_or_default(),
                            context.item_index().unwrap_or_default(),
                            context.get_string("../../prefix").unwrap_or_default()
                        ))
                        .key("position"),
                        if kind == "company" {
                            TextInput::new("company")
                                .default("Acme")
                                .required(true)
                                .helper_text(|context: Context| async move {
                                    Ok(context.get_string("company").unwrap_or_default())
                                })
                        } else {
                            TextInput::new("name")
                                .default("Ada")
                                .required(true)
                                .helper_text(|context: Context| async move {
                                    Ok(context.get_string("name").unwrap_or_default())
                                })
                        },
                        parts,
                    ))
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
                .schema((
                    TextInput::new("country"),
                    TextInput::new("city").required(true).after_state_updated(
                        |context: Context| async move {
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
                        },
                    ),
                    TextInput::new("postcode"),
                ))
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
        .schema((
            Repeater::new("members")
                .default_items(0)
                .cloneable(true)
                .max_items_for_processing(2)
                .schema([TextInput::new("name")]),
            Repeater::new("notes")
                .default_items(0)
                .schema([TextInput::new("text")]),
        ))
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
        .schema((
            TextInput::new("name"),
            tool("tool"),
            tool("locked_tool").disabled(true),
            tool("hidden_tool").hidden(true),
        ))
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
        .schema((
            Select::new("count").options([("3", "Three")]),
            Select::new("ids")
                .multiple(true)
                .options([("1", "One"), ("2", "Two")]),
            Repeater::new("members").default_items(0)
                .schema([TextInput::new("name")]),
        ))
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
        .schema((
            TextInput::new("name"),
            TextInput::new("secret").hidden(true),
        ))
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
                .schema([TextInput::new("inner")
                    .submitted_when_disabled(true)
                    .after_state_updated(touch("inner"))])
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
                .schema([approved])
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
        .schema((
            TextInput::new("plan"),
            Repeater::new("seats")
                .default_items(0)
                .max_items_for_processing(|context: Context| async move {
                    Ok(
                        if context.state().get_string("plan").as_deref() == Some("pro") {
                            10
                        } else {
                            2
                        },
                    )
                })
                .schema([TextInput::new("email")]),
        ))
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// Texts that compare an amount with numbers.
fn amounts() -> Form {
    Form::new("amounts")
        .schema((
            TextInput::new("amount"),
            Text::new("").key("over").content(when(
                state("amount").is_greater_than(10000.0),
                "over",
                "not over",
            )),
            Text::new("").key("under").content(when(
                state("amount").is_less_than(-10000.0),
                "under",
                "not under",
            )),
        ))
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
                .schema([TextInput::new("inner")])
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
        .schema([Repeater::new("members")
            .default_items(0)
            .cloneable(true)
            .schema([TextInput::new("name")])])
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// A repeater whose items' field has a hook, and a text that counts the times it ran.
fn busy() -> Form {
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);

    Form::new("busy")
        .schema((
            Repeater::new("entries")
                .default_items(0)
                .max_items_for_processing(200)
                .schema([
                    TextInput::new("text").after_state_updated(move |_: Context| {
                        counted.fetch_add(1, Ordering::SeqCst);
                        async { Ok(()) }
                    }),
                ]),
            Text::new("").key("runs").content(move |_: Context| {
                let runs = runs.load(Ordering::SeqCst);
                async move { Ok(format!("{runs} hooks ran")) }
            }),
        ))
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
            Repeater::new("teams").default_items(0).cloneable(true).schema((
                TextInput::new("name")
                        .required(true)
                        .helper_text(|context: Context| async move {
                            Ok(format!("Team {}", context.get_string("name").unwrap_or_default()))
                        }),
                Repeater::new("members").default_items(0)
                    .schema((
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
                        TextInput::new("copy"),
                    )),
            )),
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
        .schema((
            Section::new("Address").state_path("address").schema((
                TextInput::new("city"),
                Repeater::new("lines")
                    .default_items(0)
                    .schema([TextInput::new("line")]),
            )),
            Repeater::new("members").default_items(0).schema((
                TextInput::new("name"),
                Section::new("Meta")
                    .state_path("meta")
                    .schema([TextInput::new("role").required(true)]),
            )),
            Text::new("").key("received").content(move |_: Context| {
                let values = shown.lock().expect("lock").clone();
                async move { Ok(values.unwrap_or_else(|| "Nothing received".to_owned())) }
            }),
        ))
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
        .schema((
            Repeater::new("bare").default_items(0).add_action_label(""),
            Repeater::new("members")
                .default_items(0)
                .schema([TextInput::new("name")]),
            TextInput::new("trigger").after_state_updated(|context: Context| async move {
                context.state().set("members", json!(["a", "b"]));
                context.state().set("members.a.name", "Ada");

                Ok(())
            }),
            TextInput::new("watch").after_state_updated(|context: Context| async move {
                let kind = if context.old().is_string() {
                    "text"
                } else {
                    "not text"
                };
                context.state().set("seen", kind);

                Ok(())
            }),
            TextInput::new("seen"),
        ))
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// Settings that expressions work out from the form's state, in the browser and on the server.
fn expressions() -> Form {
    Form::new("expressions")
        .schema((
            Select::new("contact_by").options([("email", "Email"), ("phone", "Phone")]),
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
                .required(state("contact_by").is_filled()),
            TextInput::new("company"),
            Section::new("Company")
                .key("company_details")
                .visible(state("company").is_filled())
                .schema([TextInput::new("vat").required(true)]),
            TextInput::new("age"),
            TextInput::new("guardian")
                .hidden(state("age").is_greater_than(17.0))
                .required(true),
            Repeater::new("rows").default_items(0).schema((
                TextInput::new("qty"),
                TextInput::new("note")
                    .visible(state("qty").is_greater_than(0.0))
                    .required(true),
            )),
            TextInput::new("lock"),
            Section::new("Locks")
                .key("locks")
                .disabled(state("lock").is("yes"))
                .schema([TextInput::new("locked_name").required(true)]),
            TextInput::new("probe"),
            Text::new(when(state("probe").is_in(["a", "b"]), "in", "out")),
            Text::new(when(state("probe").is(1), "one", "not one")),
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
            )),
            Text::new(when(state("rows").is_in(["k1"]), "has k1", "no k1")),
            Text::new(when(state("probe").is_filled(), "filled", "blank")),
        ))
        .submit_using(|_, _: Value| async { Ok(()) })
}

/// The page whose forms cover combinations of settings, one form for each case file in an area
/// that names it, kept apart from the `conformance` page so its cases don't shift those pages'
/// indexes.
fn combinations() -> Page {
    Page::new("combinations").title("Combinations").content((
        values(),
        checks(),
        shapes(),
        branches(),
        paths(),
        containers(),
        defaults(),
        nested_submission(),
        liveness(),
        everything(),
        choices(),
        customs(),
        bubbling(),
    ))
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
fn accepting(key: &str, schema: impl Into<Schema>) -> Form {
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
    fn new(name: &str, schema: impl Into<Schema>) -> Self {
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
                .default_items(0)
                .schema([TextInput::new("label")])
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
        (
            TextInput::new("text"),
            Select::new("pick").options([("1", "One")]),
            Select::new("picks").multiple(true).options([("1", "One")]),
            TextInput::new("short").max_length(3),
            TextInput::new("needed").required(true),
        ),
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
                .default_items(0)
                .schema([TextInput::new("name")])
                .into(),
            Repeater::new("keyed")
                .default_items(0)
                .schema([TextInput::new("name")])
                .into(),
            TextInput::new("secret")
                .hidden(|_: Context| async { Ok(true) })
                .into(),
            TextInput::new("locked").disabled(true).into(),
            Repeater::new("rows")
                .default_items(0)
                .schema((
                    TextInput::new("qty").after_state_updated(|context: Context| async move {
                        let qty = context.get_string("qty").unwrap_or_default();
                        context.set("meta.note", format!("{qty} ordered"));

                        Ok(())
                    }),
                    Section::new("Meta")
                        .state_path("meta")
                        .schema([TextInput::new("note")]),
                ))
                .into(),
            Repeater::new("list")
                .default_items(0)
                .after_state_updated(log("list"))
                .schema(
                    [Section::new("Row").after_state_updated(log("row")).schema((
                        TextInput::new("clear").after_state_updated(
                            |context: Context| async move {
                                context.set("../../list", json!([]));

                                Ok(())
                            },
                        ),
                        TextInput::new("replace").after_state_updated(
                            |context: Context| async move {
                                context.set(
                                    "../../list",
                                    json!([{ "clear": "new", "replace": "new" }]),
                                );

                                Ok(())
                            },
                        ),
                    ))],
                )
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
        (
            Repeater::new("items").default_items(0).schema((
                Select::new("kind")
                    .options([("person", "Person"), ("company", "Company")])
                    .live(true),
                TextInput::new("summary"),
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
                                                context.get_string("person").unwrap_or_default()
                                            ))
                                        },
                                    ),
                                )]
                            },
                        )
                    }),
            )),
            Section::new("Profile").state_path("profile").schema((
                TextInput::new("mode").live(true),
                Section::new("Extra")
                    .key("extra")
                    .schema(|context: Context| async move {
                        Ok(if context.get_string("mode").as_deref() == Some("long") {
                            vec![Component::from(TextInput::new("bio").default("A long bio"))]
                        } else {
                            vec![Component::from(TextInput::new("tagline").default("Short"))]
                        })
                    }),
            )),
        ),
    )
}

/// Live fields that render keys relative to keyed sections and repeater items, a field whose key
/// isn't its name, and components that a closure gives one key.
fn paths() -> Form {
    accepting(
        "paths",
        (
            TextInput::new("title").live(true),
            TextInput::new("dup"),
            Repeater::new("rows").default_items(0).schema((
                TextInput::new("note"),
                Section::new("Box").key("box").schema([TextInput::new("a")
                    .live(true)
                    .partially_render_components_after_state_updated(["../note", "/title"])]),
                Section::new("Meta")
                    .state_path("meta")
                    .schema([TextInput::new("b")
                        .live(true)
                        .partially_render_components_after_state_updated(["note"])]),
            )),
            Select::new("owner")
                .key("finder")
                .live(true)
                .partially_render_after_state_updated(true)
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    let Some(search) = search else {
                        return Ok(Vec::new());
                    };
                    let title = context.get_string("title").unwrap_or_default();

                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} for {title}"),
                    )])
                }))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .map(|value| SelectOption::new(value.clone(), format!("Owner {value}")))
                        .collect())
                }),
            Section::new("Twins").schema(|context: Context| async move {
                Ok(if context.get_string("dup").as_deref() == Some("yes") {
                    vec![TextInput::new("twin"), TextInput::new("twin")]
                } else {
                    vec![TextInput::new("twin")]
                })
            }),
        ),
    )
}

/// Repeaters inside keyed sections with state paths, inside items with sections and repeaters
/// of their own, and inside disabled and hidden sections, and a custom component inside an item.
fn containers() -> Form {
    accepting(
        "containers",
        (
            Section::new("Team")
                .key("team")
                .state_path("team")
                .schema([Repeater::new("members")
                    .default_items(0)
                    .schema([TextInput::new("name")])]),
            Repeater::new("groups")
                .default_items(0)
                .cloneable(true)
                .schema((
                    TextInput::new("title"),
                    Section::new("Info")
                        .state_path("info")
                        .schema([TextInput::new("note")]),
                    Repeater::new("subs")
                        .default_items(0)
                        .schema([TextInput::new("x")]),
                    CustomComponent::new("filler", json!({}))
                        .key("filler")
                        .write_method("fill", |context: Context, _: IgnoredAny| async move {
                            context.set("title", "Filled");
                            context.set("info.note", "Noted");

                            Ok(())
                        }),
                )),
            Section::new("Frozen")
                .key("frozen")
                .disabled(true)
                .schema([Repeater::new("frozen_list")
                    .default_items(0)
                    .schema([TextInput::new("x")])]),
            Section::new("Gone")
                .key("gone")
                .hidden(true)
                .schema([Repeater::new("gone_list")
                    .default_items(0)
                    .schema([TextInput::new("x")])]),
        ),
    )
}

/// Defaults that read the fields beside them in a repeater's item, in a disabled field and in a
/// field that a closure hides, and a select's default with a fill of `null` or none.
fn defaults() -> Form {
    accepting(
        "defaults",
        (
            Select::new("picked").options([("a", "A")]).default("a"),
            Select::new("unpicked").options([("a", "A")]).default("a"),
            Repeater::new("rows").default_items(0).schema((
                TextInput::new("base").default("b"),
                TextInput::new("derived").default(|context: Context| async move {
                    Ok(format!(
                        "{}!",
                        context.get_string("base").unwrap_or_default()
                    ))
                }),
                Section::new("Meta")
                    .state_path("meta")
                    .schema([
                        TextInput::new("inner").default(|context: Context| async move {
                            Ok(format!(
                                "{}?",
                                context.get_string("../base").unwrap_or_default()
                            ))
                        }),
                    ]),
                TextInput::new("locked").disabled(true).default("L"),
                TextInput::new("secret")
                    .hidden(|_: Context| async { Ok(true) })
                    .default("S"),
            )),
        ),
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
                .default_items(0)
                .schema((
                    TextInput::new("code"),
                    TextInput::new("name").submit_using(
                        |context: Context, value: Value| async move {
                            let code = context.get_string("code").unwrap_or_default();

                            Ok(Value::from(format!(
                                "{}/{code}",
                                value.as_str().unwrap_or_default()
                            )))
                        },
                    ),
                    Section::new("Meta").state_path("meta").schema((
                        TextInput::new("note").submitted(false),
                        TextInput::new("kept"),
                    )),
                    Repeater::new("drafts")
                        .default_items(0)
                        .submitted(false)
                        .schema([TextInput::new("d")]),
                    TextInput::new("locked")
                        .disabled(true)
                        .submitted_when_disabled(|context: Context| async move {
                            Ok(context.get_string("code").as_deref() == Some("keep"))
                        })
                        .submit_using(|_, value: Value| async move {
                            Ok(Value::from(
                                value.as_str().unwrap_or_default().to_uppercase(),
                            ))
                        }),
                ))
                .into(),
            Repeater::new("extras")
                .default_items(0)
                .hidden(state("show").is_blank())
                .submitted_when_hidden(true)
                .schema([TextInput::new("e")])
                .into(),
            Repeater::new("teams")
                .default_items(0)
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
                            .default_items(0)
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
                .default_items(0)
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
                .default_items(0)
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
        (
            TextInput::new("tier"),
            Select::new("plan").options(|context: Context| async move {
                let basic = context.get_string("tier").as_deref() == Some("basic");

                Ok(vec![
                    SelectOption::new("free", "Free"),
                    SelectOption::new("pro", "Pro").disabled(basic),
                ])
            }),
            Select::new("dup").options([
                SelectOption::new("a", "First").disabled(true),
                SelectOption::new("a", "Second"),
                SelectOption::new("a", "Third"),
            ]),
            Repeater::new("orders").default_items(0).schema((
                Select::new("country")
                    .options([("fr", "France"), ("gb", "United Kingdom")])
                    .live(true),
                Select::new("city").options(|context: Context| async move {
                    Ok(match context.get_string("country").as_deref() {
                        Some("fr") => vec![SelectOption::new("paris", "Paris")],
                        Some("gb") => vec![SelectOption::new("london", "London")],
                        _ => Vec::new(),
                    })
                }),
                Select::new("owner")
                    .searchable(true)
                    .options(SelectOptions::remote(|context, search| async move {
                        let Some(search) = search else {
                            return Ok(Vec::new());
                        };
                        let country = context
                            .get_string("country")
                            .unwrap_or_else(|| "-".to_owned());

                        Ok(vec![SelectOption::new(
                            "1",
                            format!("{search} in {country}"),
                        )])
                    }))
                    .get_option_labels_using(|_, values: Vec<String>| async move {
                        Ok(values
                            .into_iter()
                            .map(|value| SelectOption::new(value.clone(), format!("Owner {value}")))
                            .collect())
                    }),
            )),
            Select::new("people")
                .multiple(true)
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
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
                }),
            Text::new("").key("labels").content(move |_: Context| {
                let labels = labels.load(Ordering::SeqCst);
                async move { Ok(format!("{labels} labels")) }
            }),
        ),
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
            Checklist::new("checks", vec![TextInput::new("entry")])
                .max_items_for_processing(2)
                .into(),
            Repeater::new("rows")
                .default_items(0)
                .schema([Bag::new("bag")])
                .into(),
            CustomComponent::new("card", json!({}))
                .key("card")
                .state_path("card")
                .schema(|_| async { Ok([TextInput::new("title").default("Untitled")]) })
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
        (
            TextInput::new("log"),
            Section::new("Outer")
                .after_state_updated(log("old-section"))
                .clear_after_state_updated_hooks()
                .after_state_updated(log("outer"))
                .schema((
                    Section::new("Inner")
                        .after_state_updated(log("inner"))
                        .schema((
                            TextInput::new("a")
                                .after_state_updated(log("first"))
                                .after_state_updated(log("second"))
                                .clear_after_state_updated_hooks()
                                .after_state_updated(log("a")),
                            TextInput::new("b").after_state_updated(log("b")),
                        )),
                    Repeater::new("rows")
                        .default_items(0)
                        .partially_render_components_after_state_updated(["/log"])
                        .after_state_updated(log("rows"))
                        .schema(
                            [Section::new("Row").after_state_updated(log("row")).schema([
                                TextInput::new("x")
                                    .required(true)
                                    .after_state_updated(log("x")),
                            ])],
                        ),
                )),
            CustomComponent::new("wrap", json!({}))
                .key("wrap")
                .after_state_updated(log("wrap"))
                .schema([Repeater::new("list")
                    .default_items(0)
                    .after_state_updated(log("list"))
                    .schema([TextInput::new("y")])]),
        ),
    )
    .after_state_updated(log("old-form"))
    .clear_after_state_updated_hooks()
    .after_state_updated(log("form"))
}

/// Forms with a replaced key and extra attributes, hidden, invisible and disabled.
fn form_settings() -> Page {
    let form = |key: &str| {
        Form::new(key)
            .schema([TextInput::new("name")])
            .submit_using(|_, _: Value| async { Ok(()) })
    };

    Page::new("form-settings").content([
        form("draft")
            .key("shown")
            .extra_attributes([("class", "compact"), ("data-step", "one")]),
        form("concealed").hidden(true),
        form("absent").visible(false),
        form("locked").disabled(true),
    ])
}

fn checkout() -> Page {
    let received = Arc::default();
    let filled = Arc::clone(&received);
    let address = recording_into(
        "address",
        vec![
            TextInput::new("name")
                .required(true)
                .after_state_updated(|context: Context| async move {
                    context.set("copy", context.get("name"));
                    Ok(())
                })
                .into(),
            TextInput::new("copy").into(),
        ],
        received,
    )
    .fill_using(move |_| {
        let values = filled.lock().expect("lock").clone();
        async move { Ok(values.unwrap_or_else(|| json!({"name":"", "copy":""}))) }
    });

    Page::new("checkout")
        .register_navigation(false)
        .title("Checkout")
        .breadcrumbs([
            Breadcrumb::new("Orders").url("/admin/orders"),
            Breadcrumb::new("Checkout"),
        ])
        .heading(Schema::start(("Order", Text::new("Draft").badge(true))))
        .subheading((
            "Shipping details",
            Text::new("Tomorrow").key("delivery").lazy_loaded(true),
        ))
        .header_actions(Schema::end([Action::new("save").submit_form("address")]))
        .content([
            Form::new("payment").schema([TextInput::new("name")]),
            address,
        ])
        .footer(
            Schema::center([
                Action::new("help").action(Method::write(|_, _: IgnoredAny| async { Ok("Help") }))
            ])
            .root_heading_level(3),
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
        .pages(vec![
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
            Page::new("join").register_navigation(false).content([
                Form::new("invitation")
                    .submit_directly(true)
                    .schema([TextInput::new("code").required(true).min_length(5)])
                    .submit_using(|_, data: Value| async move {
                        if data["code"] == "expired" {
                            return Err(InvalidInput::new()
                                .with("code", "Invitation expired.")
                                .into());
                        }
                        Ok(())
                    }),
                Form::new("contact")
                    .header(|_| async {
                        Ok(Schema::center(
                            TextInput::new("note").default("Header").required(true),
                        ))
                    })
                    .footer(Schema::end((
                        TextInput::new("note").default("Footer"),
                        Action::new("cancel").url("/navigation"),
                    )))
                    .success_notification_title(|context: Context| async move {
                        Ok(format!(
                            "Sent {}",
                            context.get_string("header.note").unwrap_or_default()
                        ))
                    })
                    .failure_notification_title("Could not send.")
                    .submit_action(|action: Action| action.disabled(state("code").is_blank()))
                    .submit_action_label("Send")
                    .schema([TextInput::new("code").required(true)]),
                Form::new("other")
                    .submit_directly(true)
                    .submit_action(false)
                    .schema([TextInput::new("code").required(true)])
                    .header(Schema::end(Action::new("send").submit_form("other")))
                    .footer("Removed")
                    .without_footer(),
            ]),
            Page::simple("welcome").content([Center::new().max_width(Width::Large).schema([
                Form::new("project").schema((
                    TextInput::new("name").required(true),
                    Repeater::new("tasks")
                        .default_items(0)
                        .schema([Center::new()
                            .max_width(when(
                                state("title").is_filled(),
                                Width::Medium,
                                Width::Small,
                            ))
                            .schema([TextInput::new("title")])]),
                )),
            ])]),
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

fn drafts() -> Panel {
    #[laravel::query]
    struct Drafts {
        alerts: Option<String>,
    }

    Panel::new("drafts")
        .brand_name("Drafts")
        .error_notifications(false)
        .unsaved_changes_alerts(|context: Context| async move {
            Ok(context.request().query::<Drafts>().await?.alerts.is_some())
        })
        .pages([
            Page::new("notes").unsaved_data_changes_alert(true),
            Page::new("reports").content([
                Action::new("share").modal(Modal::new()),
                Action::new("archive").modal(Modal::new().unsaved_changes_alert(false)),
            ]),
        ])
}

fn sidebar() -> Panel {
    #[laravel::query]
    struct Sidebar {
        #[default]
        layout: String,
    }

    Panel::new("sidebar")
        .brand_name("Shop")
        .error_notifications(false)
        .sidebar_collapsible_on_desktop(|context: Context| async move {
            Ok(context.request().query::<Sidebar>().await?.layout == "icons")
        })
        .sidebar_fully_collapsible_on_desktop(|context: Context| async move {
            Ok(context.request().query::<Sidebar>().await?.layout == "full")
        })
        .collapsible_navigation_groups(false)
        .navigation_groups([
            NavigationGroup::new("Sales")
                .collapsible(true)
                .without_collapsible(),
            NavigationGroup::new("Settings").collapsed(true),
        ])
        .pages([
            Page::new("orders").navigation_group("Sales"),
            Page::new("billing").navigation_group("Settings"),
            Page::simple("welcome"),
        ])
}

fn replace_edit_tokens(data: &mut Value, baseline: &Value, details: &Value, comparison: &Value) {
    let token = match data["editBaseline"].as_str() {
        Some("$editBaseline") => Some(baseline),
        Some("$detailsBaseline") => Some(details),
        _ => None,
    };
    if let Some(token) = token {
        assert!(token.is_string(), "previous edit baseline");
        data["editBaseline"] = token.clone();
    }
    if data["resolutions"]["headline"]["token"] == "$comparison" {
        assert!(comparison.is_string(), "previous comparison");
        data["resolutions"]["headline"]["token"] = comparison.clone();
    }
}

fn shop() -> Panel {
    Panel::new("shop")
        .error_notifications(false)
        .pages([
            Page::new("archive").register_navigation(false),
            Page::new("orders")
                .navigation_group("Sales")
                .navigation_parent_item("manage")
                .navigation_badge(|_: Context| async { Ok(0.to_string()) })
                .navigation_badge_color(Color::Warning)
                .navigation_badge_tooltip("Outstanding orders"),
            Page::new("returns")
                .navigation_group("Sales")
                .navigation_sort(4),
            Page::new("orphan")
                .navigation_group("Other")
                .navigation_parent_item("manage"),
        ])
        .navigation_items([
            NavigationItem::new("Help")
                .url("https://example.org/help")
                .open_url_in_new_tab(true)
                .icon(Heroicon::OutlinedQuestionMarkCircle)
                .extra_attributes([("data-track", "help")]),
            NavigationItem::new("Manage")
                .key("manage")
                .group("Sales")
                .child_items([NavigationItem::new("Export").url("/export").sort(2)]),
            NavigationItem::new("Support")
                .url("/support")
                .group("Sales")
                .sort(5)
                .badge("New")
                .badge_color(Color::Success),
            NavigationItem::new("Hidden")
                .url("/hidden")
                .group("Empty")
                .hidden(true),
        ])
}

/// The `plugins` fixture panel, whose plugin adds pages after the panel's own.
fn plugins() -> Panel {
    Panel::new("plugins")
        .plugin(ConformancePlugin::new().currency("GBP"))
        .pages([Page::new("overview")])
}

/// Adds a page that shows the panel's currency, as a billing crate's plugin would.
struct ConformancePlugin {
    currency: String,
}

impl ConformancePlugin {
    fn new() -> Self {
        Self {
            currency: "USD".to_owned(),
        }
    }

    fn currency(mut self, currency: &str) -> Self {
        currency.clone_into(&mut self.currency);
        self
    }
}

impl Plugin for ConformancePlugin {
    fn register(&self, panel: Panel) -> Panel {
        panel.pages([
            Page::new("revenue").content([Text::new(|context: Context| async move {
                let plugin = context.plugin::<ConformancePlugin>().or_abort(404)?;
                Ok(format!("Revenue in {}", plugin.currency))
            })]),
            Page::new("private")
                .authorize_access(Access::deny_with_status(403))
                .content([Form::new("details").schema([TextInput::new("name")])]),
        ])
    }
}

fn projects() -> Panel<User> {
    Panel::new("projects")
        .brand_name("Projects")
        .login::<User>()
        .can_access_panel(true)
        .profile((User::name, User::email, User::email_verified_at))
        .revealable_passwords(false)
        .login_page(|page| {
            page.form(|fields| {
                (
                    fields
                        .email
                        .label("Work email")
                        .helper_text("Use your company address."),
                    fields.password,
                )
            })
            .form_content_component(|form| {
                form.submit_using(|_, data: Value| async move {
                    if data["email"] != "asha@example.com" {
                        return Err(InvalidInput::new()
                            .with("email", "Use your company address.")
                            .into());
                    }
                    Ok(())
                })
            })
            .content(|header, form| {
                Schema::new((
                    header.heading("Welcome back"),
                    Section::new("").schema((
                        Text::new("Sign in to view your projects."),
                        form.submit_action_label("Continue")
                            .submit_action(|action: Action| {
                                action.icon(Heroicon::ArrowRight).color(Color::Success)
                            }),
                    )),
                ))
                .columns(2)
            })
        })
}

fn directory() -> Schema {
    #[laravel::query]
    struct Directory {
        team: String,
    }

    Schema::new((
        Form::new("filters").submit_action(false).schema((
            TextInput::new("country"),
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|context, search| async move {
                    let Some(search) = search else {
                        return Ok(Vec::new());
                    };
                    let country = context.get_string("country").unwrap_or_default();
                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} in {country}"),
                    )])
                }))
                .get_option_labels_using(|_, _: Vec<String>| async { Ok(Vec::new()) }),
        )),
        CustomComponent::new("directory", json!({}))
            .key("summary")
            .method("team", |context: Context, _: IgnoredAny| async move {
                Ok(context.request().query::<Directory>().await?.team)
            })
            .write_method::<_, (), _, _>("save", |_, _: IgnoredAny| async {
                panic!("unexpected write")
            }),
    ))
    .name("directory")
    .inputs([("team", [Rule::required(), Rule::one_of(["north", "south"])])])
}

// Each shard is its own test, so libtest runs them on parallel threads, each with its own database.
const CONFORMANCE_SHARDS: usize = 4;

#[laravel::test]
async fn conformance_cases_pass_in_shard_1() {
    conformance_cases_pass(0).await;
}

#[laravel::test]
async fn conformance_cases_pass_in_shard_2() {
    conformance_cases_pass(1).await;
}

#[laravel::test]
async fn conformance_cases_pass_in_shard_3() {
    conformance_cases_pass(2).await;
}

#[laravel::test]
async fn conformance_cases_pass_in_shard_4() {
    conformance_cases_pass(3).await;
}

/// Runs every case whose position in the sorted list falls in this shard.
#[expect(
    clippy::too_many_lines,
    reason = "each case shares its app, edit tokens, subscription and uploads across steps"
)]
async fn conformance_cases_pass(shard: usize) {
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

    for path in cases.into_iter().skip(shard).step_by(CONFORMANCE_SHARDS) {
        let name = path
            .strip_prefix(&root)
            .unwrap_or(&path)
            .display()
            .to_string();
        let mut case: Value = serde_json::from_str(&fs::read_to_string(&path).expect("case"))
            .expect("the case is JSON");
        let history_case = name.starts_with("cases/history/");
        let panel = if history_case {
            history::panel()
        } else {
            fixture().middleware(common::request_locale)
        };
        let top = Panel::new("top")
            .brand_name("Support")
            .error_notifications(false)
            .top_navigation(true);
        let panels = vec![
            panel,
            navigation(),
            sidebar(),
            top,
            drafts(),
            shop(),
            plugins(),
        ];
        let builder = user::configure(panels)
            .with_routing(|routing, _| {
                routing.web(|route| directory().register(route));
            })
            .with_providers(|providers| {
                providers.add(
                    Panel::new("staff")
                        .brand_name("Staff")
                        .login::<User>()
                        .can_access_panel(true),
                );
                providers.add(
                    Panel::new("secure")
                        .can_access_panel::<User>(true)
                        .multi_factor_authentication(AppAuthentication::new().recoverable(true))
                        .requires_multi_factor_authentication(true),
                );
                providers.add(projects());
                let realtime = Realtime::new().observe::<Post>();
                // The live history timeline signals its article.
                let realtime = if history_case {
                    realtime.observe::<persistence::Article>()
                } else {
                    realtime
                };
                providers.add(realtime.scope_using(|_| async { Ok("reader".to_owned()) }));
            });
        let app = if history_case {
            history::app(builder).await.expect("history fixture")
        } else if name.starts_with("cases/persistence/") {
            let app = builder.with_migrations(persistence::migrations()).create();
            app.scope(persistence::seed)
                .await
                .expect("persistence fixture");
            app
        } else if name.starts_with("cases/checkbox-list/relationship-") {
            let app = builder.with_migrations(member_roles::migrations()).create();
            app.scope(member_roles::seed)
                .await
                .expect("member roles fixture");
            app
        } else if name.starts_with("cases/tables/relationship-select-filters") {
            let app = builder.with_migrations(member_roles::migrations()).create();
            app.scope(async || {
                member_roles::seed().await?;
                member_roles::seed_filters().await
            })
            .await
            .expect("member role filters fixture");
            app
        } else {
            builder.create()
        };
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
        let mut realtime_scope: Option<Value> = None;
        let mut navigation_scope: Option<Value> = None;
        let mut baseline = Value::Null;
        let mut details_baseline = Value::Null;
        let mut comparison = Value::Null;
        for (index, step) in steps.iter_mut().enumerate() {
            let mut want = expected(&step["response"]);
            if let Some(data) = step["request"].get_mut("json") {
                replace_edit_tokens(data, &baseline, &details_baseline, &comparison);
                if data["arguments"]["scope"] == "$realtimeScope" {
                    data["arguments"]["scope"] =
                        realtime_scope.clone().expect("real-time subscription");
                }
                if data["arguments"]["scope"] == "$navigationScope" {
                    data["arguments"]["scope"] =
                        navigation_scope.clone().expect("navigation subscription");
                }
            }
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
            if matches!(
                step["request"]["path"].as_str(),
                Some("/admin/persistence" | "/admin/manual-edit")
            ) && want["status"] == 200
            {
                let body = response.json();
                if step["request"]["method"] == "GET" {
                    let index = usize::from(step["request"]["path"] == "/admin/persistence");
                    baseline =
                        body["props"]["page"]["schema"][index]["props"]["editBaseline"].clone();
                    details_baseline =
                        body["props"]["page"]["schema"][2]["props"]["editBaseline"].clone();
                } else if step["request"]["json"]["component"] == "details"
                    && let Some(extended) = body.get("editBaseline")
                {
                    details_baseline = extended.clone();
                }
                if let Some(token) = body["conflict"]["fields"][0].get("token") {
                    comparison = token.clone();
                }
            }
            if step["request"]["method"] == "GET"
                && matches!(
                    step["request"]["path"].as_str(),
                    Some(
                        "/admin/record-updates"
                            | "/admin/shipment"
                            | "/admin/live-tasks"
                            | "/admin/live-list"
                    )
                )
            {
                realtime_scope = response
                    .json()
                    .pointer("/props/page/schema/0/realtime/scope")
                    .cloned();
            }
            if step["request"]["method"] == "GET"
                && let Ok(body) = serde_json::from_str::<Value>(&response.text())
                && let Some(scope) = body.pointer("/props/panel/realtimeNavigationBadges/0/scope")
            {
                navigation_scope = Some(scope.clone());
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

    for (name, want) in expected
        .get("headers")
        .and_then(Value::as_object)
        .into_iter()
        .flatten()
    {
        let got = response.header(name);
        if got.is_none() || (want != "$any" && got != want.as_str()) {
            problems.push(format!("header {name} is {got:?}, expected {want}"));
        }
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
