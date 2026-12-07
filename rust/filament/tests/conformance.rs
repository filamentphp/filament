//! The shared conformance cases in `conformance/cases/`, which Go runs too, against the fixture
//! panel that `conformance/README.md` describes.

mod common;

use std::fmt::Write as _;
use std::fs;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::expr::{all, any, case, state, switch, value, when};
use filament::forms::{Form, InputType, Repeater, Select, SelectOption, TextInput};
use filament::schema::{Component, CustomComponent, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value};

/// The fixture panel, which `go/filament/conformance_test.go` builds the same way. Its form fills
/// with the values of its last submission.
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
                Section::new("Profile").description("Who you are").schema([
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
                .search_using(|context: Context, search: String| async move {
                    let country = context.state().get_string("country").unwrap_or_else(|| "-".to_owned());

                    Ok(vec![SelectOption::new("1", format!("{search} in {country}"))])
                })
                .option_label_using(|_, value: String| async move { Ok(Some(format!("User {value}"))) })
                .into(),
            Select::new("reviewers")
                .multiple(true)
                .search_using(|_, _: String| async { Ok(Vec::new()) })
                .option_label_using(|_, value: String| async move { Ok(Some(format!("User {value}"))) })
                .into(),
            Select::new("secret")
                .hidden(true)
                .search_using(|_, _: String| async { Ok(vec![SelectOption::new("1", "One")]) })
                .option_label_using(|_, value: String| async move { Ok(Some(value)) })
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
        .submit(move |_, values: Value| {
            *submitted.lock().expect("lock") = values;
            async { Ok(()) }
        });

    let edges = edges();

    let expressions = expressions();

    Panel::new("admin").pages([Page::new("conformance").title("Conformance").schema(
        [
            Component::from(Text::new("Fill in the form.")),
            form.into(),
            edges.into(),
            expressions.into(),
        ]
        .into_iter()
        .chain(area_forms()),
    )])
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

    forms
}

/// A form whose submit handler keeps the values it receives, and whose last component, a text
/// keyed `received`, lists them: each by its path, sorted, with its JSON value.
fn recording(key: &str, mut schema: Vec<Component>) -> Form {
    let received = Arc::new(Mutex::new(None::<Value>));
    let listed = Arc::clone(&received);

    schema.push(
        Text::new("")
            .key("received")
            .content(move |_: Context| {
                let values = listed.lock().expect("lock").clone();
                async move { Ok(values.map_or_else(|| "Nothing received".to_owned(), |values| received_paths(&values))) }
            })
            .into(),
    );

    Form::new(key).schema(schema).submit(move |_, values: Value| {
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
            Component::from(TextInput::new("country").live(true).renders_only(["city"])),
            TextInput::new("region").live(true).renders_only_itself(true).into(),
            TextInput::new("city").into(),
            TextInput::new("name").live(true).into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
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
                .schema_using(|context: Context| async move {
                    Ok(if context.get_string("type").as_deref() == Some("company") {
                        vec![
                            Component::from(TextInput::new("company_name").required(true)),
                            TextInput::new("vat").default("GB").into(),
                        ]
                    } else {
                        vec![Component::from(TextInput::new("first_name").required(true))]
                    })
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
            TextInput::new("pin").hidden(true).submitted_when_hidden(true).into(),
            TextInput::new("plan")
                .disabled(true)
                .submitted_when_disabled(true)
                .into(),
            TextInput::new("email")
                .submitted_state_using(|_, value: Value| async move {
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
        .max_items(4)
        .schema([
            Component::from(
                Repeater::new("members")
                    .max_items(2)
                    .schema([Component::from(TextInput::new("name"))]),
            ),
            Repeater::new("notes")
                .schema([Component::from(TextInput::new("text"))])
                .into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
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
        .submit(|_, _: Value| async { Ok(()) })
}

/// A form whose submit handler rejects every name.
fn rejecting() -> Form {
    Form::new("rejecting")
        .schema([TextInput::new("name")])
        .submit(|_, _: Value| async { Err::<(), _>(InvalidInput::new().with("name", "The name is taken.").into()) })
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
        .submit(|_, _: Value| async { Ok(()) })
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
        .submit(|_, _: Strict| async { Ok(()) })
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
                .disabled(state("approved").blank())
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
                .max_items(|context: Context| async move {
                    Ok(if context.state().get_string("plan").as_deref() == Some("pro") {
                        10
                    } else {
                        2
                    })
                })
                .schema([Component::from(TextInput::new("email"))])
                .into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
}

/// Texts that compare an amount with numbers.
fn amounts() -> Form {
    Form::new("amounts")
        .schema([
            Component::from(TextInput::new("amount")),
            Text::new("")
                .key("over")
                .content(when(state("amount").gt(10000.0), "over", "not over"))
                .into(),
            Text::new("")
                .key("under")
                .content(when(state("amount").lt(-10000.0), "under", "not under"))
                .into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
}

/// The forms whose cases cover the limits and hidden values that keep the server safe.
fn security_forms() -> [Component; 4] {
    [concealed().into(), crowded().into(), busy().into(), secrets().into()]
}

/// Fields hidden in each way, a disabled one, and a field whose hook sets them all.
fn concealed() -> Form {
    recording(
        "concealed",
        vec![
            Component::from(
                TextInput::new("name").after_state_updated(|context: Context| async move {
                    for name in ["fixed", "closure", "inner", "shown", "locked"] {
                        context.set(name, "hooked");
                    }

                    Ok(())
                }),
            ),
            TextInput::new("fixed").hidden(true).into(),
            TextInput::new("closure").hidden(|_: Context| async { Ok(true) }).into(),
            Section::new("Hidden")
                .hidden(true)
                .schema([Component::from(TextInput::new("inner"))])
                .into(),
            TextInput::new("shown").hidden(value(true).is_true()).into(),
            TextInput::new("locked").disabled(true).into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({ "fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l" })) })
}

/// A form that holds at most 3 items, in a repeater that holds more by itself.
fn crowded() -> Form {
    Form::new("crowded")
        .max_items(3)
        .schema([Repeater::new("members").schema([Component::from(TextInput::new("name"))])])
        .submit(|_, _: Value| async { Ok(()) })
}

/// A repeater whose items' field has a hook, and a text that counts the times it ran.
fn busy() -> Form {
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);

    Form::new("busy")
        .schema([
            Component::from(Repeater::new("entries").max_items(200).schema([Component::from(
                TextInput::new("text").after_state_updated(move |_: Context| {
                    counted.fetch_add(1, Ordering::SeqCst);
                    async { Ok(()) }
                }),
            )])),
            Text::new("")
                .key("runs")
                .content(move |_: Context| {
                    let runs = runs.load(Ordering::SeqCst);
                    async move { Ok(format!("{runs} hooks ran")) }
                })
                .into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
}

/// A field hidden by a fixed value, which an expression that hides a required field reads.
fn secrets() -> Form {
    recording(
        "secrets",
        vec![
            Component::from(TextInput::new("secret").hidden(true)),
            TextInput::new("code")
                .required(true)
                .hidden(state("secret").filled())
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

/// Edge cases of fields, kept out of `form` so its cases don't depend on them.
fn edges() -> Form {
    Form::new("edges")
        .schema([
            Component::from(Repeater::new("bare").add_label("")),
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
                    let kind = if context.old().is_string() { "text" } else { "not text" };
                    context.state().set("seen", kind);

                    Ok(())
                })
                .into(),
            TextInput::new("seen").into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
}

/// Settings that expressions work out from the form's state, in the browser and on the server.
fn expressions() -> Form {
    Form::new("expressions")
        .schema([
            Component::from(Select::new("contact_by").options([("email", "Email"), ("phone", "Phone")])),
            TextInput::new("contact")
                .label(when(state("contact_by").eq("phone"), "Phone number", "Email address"))
                .input_type(switch(
                    state("contact_by"),
                    InputType::Email,
                    [case("phone", InputType::Tel)],
                ))
                .required(state("contact_by").filled())
                .into(),
            TextInput::new("company").into(),
            Section::new("Company")
                .key("company_details")
                .visible(state("company").filled())
                .schema([Component::from(TextInput::new("vat").required(true))])
                .into(),
            TextInput::new("age").into(),
            TextInput::new("guardian")
                .hidden(state("age").gt(17.0))
                .required(true)
                .into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("qty")),
                    TextInput::new("note")
                        .visible(state("qty").gt(0.0))
                        .required(true)
                        .into(),
                ])
                .into(),
            TextInput::new("lock").into(),
            Section::new("Locks")
                .key("locks")
                .disabled(state("lock").eq("yes"))
                .schema([Component::from(TextInput::new("locked_name").required(true))])
                .into(),
            TextInput::new("probe").into(),
            Text::new("")
                .content(when(state("probe").one_of(["a", "b"]), "in", "out"))
                .into(),
            Text::new("")
                .content(when(state("probe").eq(1), "one", "not one"))
                .into(),
            Text::new("")
                .content(when(
                    any([
                        state("probe").lt(-1.5),
                        all([state("probe").filled(), state("probe").eq_state("company")]),
                    ]),
                    "yes",
                    "no",
                ))
                .into(),
            Text::new("")
                .content(when(state("rows").one_of(["k1"]), "has k1", "no k1"))
                .into(),
            Text::new("")
                .content(when(state("probe").filled(), "filled", "blank"))
                .into(),
        ])
        .submit(|_, _: Value| async { Ok(()) })
}

#[laravel::test]
async fn every_conformance_case_passes() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../conformance");
    let schema: Value = serde_json::from_str(&fs::read_to_string(root.join("contract.schema.json")).expect("schema"))
        .expect("the schema is JSON");
    let mut cases = Vec::new();
    collect(&root.join("cases"), &mut cases);
    cases.sort();
    assert!(!cases.is_empty(), "no conformance cases");

    let mut failures = String::new();

    for path in cases {
        let name = path.strip_prefix(&root).unwrap_or(&path).display().to_string();
        let case: Value = serde_json::from_str(&fs::read_to_string(&path).expect("case")).expect("the case is JSON");
        let app = common::app([fixture()]);

        for (index, step) in case["steps"].as_array().expect("steps").iter().enumerate() {
            let response = send(&app, &step["request"]).await;
            let problems = check(&step["request"], &expected(&step["response"]), &response, &schema);

            if !problems.is_empty() {
                let _ = writeln!(failures, "{name}, step {}:\n  {}", index + 1, problems.join("\n  "));
                break;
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
        } else if path.extension().is_some_and(|extension| extension == "json") {
            cases.push(path);
        }
    }
}

/// The response this language should give: its own when the case accepts a difference.
fn expected(response: &Value) -> Value {
    response.get("rust").cloned().unwrap_or_else(|| response.clone())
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
    } else if let Some(body) = request.get("body") {
        pending = pending.body(body.as_str().expect("a raw body is text").to_owned());
    }

    // After the body, since `json()` sets `Content-Type` and `Accept`, and the case's own win.
    for (name, value) in request.get("headers").and_then(Value::as_object).into_iter().flatten() {
        pending = pending.header(name, value.as_str().expect("header values are text"));
    }

    pending.await
}

/// What's wrong with `response`, which should match `expected` and the contract.
fn check(request: &Value, expected: &Value, response: &TestResponse, schema: &Value) -> Vec<String> {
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

    if want.is_none() && status != 200 {
        return problems;
    }

    let Ok(body) = serde_json::from_str::<Value>(&response.text()) else {
        problems.push(format!("the body isn't JSON: {}", response.text()));

        return problems;
    };

    if let Some(want) = want {
        matches(want, &body, "$", &mut problems);
    }

    if status == 200 {
        if request["path"].as_str().is_some_and(|path| path.ends_with("/methods")) {
            conforms(schema, "MethodResponse", &body, "$", &mut problems);
        }

        if request["headers"].get("X-Inertia").is_some() {
            conforms(schema, "Panel", &body["props"]["panel"], "$.props.panel", &mut problems);
            conforms(schema, "Page", &body["props"]["page"], "$.props.page", &mut problems);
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
    root.insert("$ref".to_owned(), Value::String(format!("#/definitions/{name}")));
    let validator = jsonschema::validator_for(&Value::Object(root)).expect("the schema compiles");

    for error in validator.iter_errors(value) {
        problems.push(format!("{at}{} doesn't fit {name}: {error}", error.instance_path()));
    }
}
