use filament::forms::{Form, Repeater, TextInput};
use filament::schemas::{Component, Section};
use filament::{Context, Page};
use laravel::validation::InvalidInput;
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("fill-callbacks").content([items(), defaults(), restored()])
}

pub fn error_page() -> Page {
    Page::new("fill-callback-errors")
        .content([Form::new("failing").schema([Repeater::new("rows")
            .fill_using(|_, _| async { Err(laravel::Error::msg("cannot fill items")) })])])
}

fn items() -> Form {
    Form::new("items")
        .fill_using(|context| async move { Ok(json!({"rows": source(&context)})) })
        .schema([Repeater::new("rows")
            .record_identity(true)
            .fill_using(|_, _| async { Err(laravel::Error::msg("replaced callback ran")) })
            .fill_using(|context, value| async move {
                assert_eq!(value, source(&context));
                context.set("injected", true);
                Ok(json!({"kept": {
                    "_record": 7, "name": 42,
                    "parts": [{"_record": 9, "name": "Nested"}]
                }}))
            })
            .schema([
                Component::from(
                    TextInput::new("name").fill_using(|context, value| async move {
                        assert!(context.get("/injected").is_null());
                        assert_eq!(value, json!(42));
                        Ok(json!(43))
                    }),
                ),
                TextInput::new("removed").default("Default").into(),
                Repeater::new("parts")
                    .record_identity(true)
                    .fill_using(|_, value| async move {
                        assert_eq!(value, json!([{"_record": 9, "name": "Nested"}]));
                        Ok(json!({"child": {"_record": 9, "name": "Changed"}}))
                    })
                    .schema([
                        TextInput::new("name").fill_using(|context, value| async move {
                            assert_eq!(context.get("../../name"), json!("43"));
                            Ok(json!(format!("filled:{}", value.as_str().expect("name"))))
                        }),
                    ])
                    .into(),
            ])])
        .submit_using(reject_rows)
}

fn source(context: &Context) -> Value {
    if context.request().header("x-fill-source-object") == Some("true") {
        json!({"original": {"_record": 7, "name": "Original", "removed": "Original"}})
    } else {
        json!([{"_record": 7, "name": "Original", "removed": "Original"}])
    }
}

fn defaults() -> Form {
    Form::new("defaults")
        .schema([Repeater::new("rows").schema([Repeater::new("parts")
            .disabled(true)
            .submitted_when_disabled(true)
            .fill_using(|_, _| async { Ok(json!([{"name": "Server"}])) })
            .schema([
                TextInput::new("name")
                    .default("Unused")
                    .fill_using(|_, value| async move {
                        Ok(json!(format!("filled:{}", value.as_str().expect("name"))))
                    }),
            ])])])
        .submit_using(reject_rows)
}

async fn reject_rows(_: Context, values: Value) -> laravel::Result<()> {
    Err(InvalidInput::new()
        .with("rows", values["rows"].to_string())
        .into())
}

fn restored() -> Form {
    Form::new("restored")
        .fill_using(|_| async { Ok(json!({"outer": [{"name": "Ada"}]})) })
        .schema([
            Component::from(TextInput::new("mode").default("off")),
            Repeater::new("outer")
                .disabled(true)
                .submitted_when_disabled(true)
                .schema([
                    Component::from(TextInput::new("name")),
                    Section::new("Details")
                        .schema(|context: Context| async move {
                            Ok(if context.get_string("/mode").as_deref() == Some("on") {
                                vec![
                                    TextInput::new("t")
                                        .default("D")
                                        .fill_using(|_, value| async move {
                                            Ok(json!(format!(
                                                "filled:{}",
                                                value.as_str().expect("text")
                                            )))
                                        })
                                        .into(),
                                ]
                            } else {
                                Vec::<Component>::new()
                            })
                        })
                        .into(),
                ])
                .into(),
        ])
        .submit_using(|_, data: Value| async move {
            Err(InvalidInput::new()
                .with("outer", data["outer"].to_string())
                .into())
        })
}
