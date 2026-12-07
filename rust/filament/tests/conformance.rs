//! The shared conformance cases in `conformance/cases/`, which Go runs too, against the fixture
//! panel that `conformance/README.md` describes.

mod common;

use std::fmt::Write as _;
use std::fs;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};

use filament::expr::{all, any, case, state, switch, when};
use filament::forms::{Form, InputType, Repeater, Select, SelectOption, TextInput};
use filament::schema::{Component, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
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

    let conditions = conditions();

    Panel::new("admin").pages([Page::new("conformance").title("Conformance").schema([
        Component::from(Text::new("Fill in the form.")),
        form.into(),
        edges.into(),
        conditions.into(),
    ])])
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

/// Settings that conditions work out from the form's state, in the browser and on the server.
fn conditions() -> Form {
    Form::new("conditions")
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
