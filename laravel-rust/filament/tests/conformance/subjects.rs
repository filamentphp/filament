use filament::forms::{Form, Repeater, Select, SelectOption, TextInput};
use filament::schema::{Component, CustomComponent, Section, Text};
use filament::{Context, Page, Subject};
use laravel::model::model;
use laravel::validation::InvalidInput;
use serde_json::{Value, json};

#[model]
#[derive(Default)]
struct SubjectPost {
    pub id: String,
    pub title: String,
    pub body: Option<String>,
    pub secret: String,
}

#[model]
struct SubjectUser {
    pub id: String,
}

fn description(context: &Context) -> laravel::Result<String> {
    if context.subject_type().is_none() {
        return Ok("data-only".to_owned());
    }
    Ok(context
        .subject::<SubjectPost>()?
        .map_or_else(|| "type-only".to_owned(), |post| format!("{}:{}", post.id, post.title)))
}

fn snapshot() -> Text {
    Text::new("").content(|context: Context| async move { description(&context) })
}

#[expect(
    clippy::too_many_lines,
    reason = "the fixture groups the existing, create, and independent subject scopes"
)]
pub(super) fn page() -> Page {
    let existing = Subject::of::<SubjectPost>().resolve_using(|context: Context| async move {
        match context.request().header("x-subject-access") {
            Some("denied") => return Err(laravel::abort(403)),
            Some("missing") => return Err(laravel::abort(404)),
            _ => {}
        }
        Ok(SubjectPost {
            id: "0".to_owned(),
            title: "Original".to_owned(),
            secret: "not for the browser".to_owned(),
            ..Default::default()
        })
    });
    let dependent = Subject::of::<SubjectPost>().resolve_using(|context: Context| async move {
        let parent = context.subject::<SubjectPost>()?.expect("parent");
        Ok(SubjectPost {
            id: format!("child-{}", parent.id),
            title: parent.title.clone(),
            ..Default::default()
        })
    });
    let form = Form::new("bound")
        .subject(existing.clone())
        .fill_using(|context: Context| async move {
            let post = context.subject::<SubjectPost>()?.expect("post");
            Ok(json!({ "headline": post.title, "body": post.body, "locked": "server", "members": [{}, {}] }))
        })
        .schema([
            Component::from(
                TextInput::new("headline")
                    .attribute(SubjectPost::title)
                    .required(|context: Context| async move { Ok(context.subject::<SubjectPost>()?.is_some()) })
                    .live(true)
                    .after_state_updated(|context: Context| async move {
                        context.set("seen", description(&context)?);
                        Ok(())
                    }),
            ),
            TextInput::new(SubjectPost::body).default("fallback").into(),
            TextInput::new("missing")
                .default(|context: Context| async move { description(&context) })
                .into(),
            TextInput::new("locked").disabled(true).into(),
            TextInput::new("seen").into(),
            snapshot().into(),
            Section::new("Inherited").state_path("meta").schema([snapshot()]).into(),
            Section::new("New child")
                .subject(Subject::of::<SubjectPost>())
                .schema([snapshot()])
                .into(),
            Section::new("Data")
                .subject(Subject::none())
                .schema([snapshot()])
                .into(),
            Section::new("Child")
                .subject(dependent)
                .schema(|context: Context| async move { Ok(vec![Text::new(description(&context)?).into()]) })
                .into(),
            Repeater::new("members")
                .schema([TextInput::new("name").default(|context: Context| async move { description(&context) })])
                .into(),
            Form::new("independent").schema([snapshot()]).into(),
        ])
        .submit_using(|context: Context, input: Value| async move {
            let post = context.subject::<SubjectPost>()?.expect("post");
            let headline = input["headline"].as_str().expect("headline").to_owned();
            context.replace_subject(SubjectPost {
                id: post.id.clone(),
                title: headline.clone(),
                ..Default::default()
            })?;
            if headline == "fail" {
                return Err(InvalidInput::new().with("headline", "Try another headline.").into());
            }
            assert!(input.get("locked").is_none(), "locked field reached submission");
            Ok(())
        });
    let create = Form::new("create")
        .subject(Subject::of::<SubjectPost>())
        .fill_using(|context: Context| async move {
            Ok(context
                .subject::<SubjectPost>()?
                .map(|post| json!({ "headline": post.title })))
        })
        .schema([
            Component::from(TextInput::new("headline").attribute(SubjectPost::title)),
            snapshot().into(),
        ])
        .submit_using(|context: Context, input: Value| async move {
            context.replace_subject(SubjectPost {
                id: "created".to_owned(),
                title: input["headline"].as_str().expect("headline").to_owned(),
                ..Default::default()
            })
        });

    Page::new("subjects").schema([
        Component::from(form),
        create.into(),
        Form::new("data").schema([snapshot()]).into(),
        methods(existing.clone()).into(),
        nested(existing).into(),
        roles().into(),
        probe().subject(Subject::of::<SubjectPost>()).into(),
    ])
}

fn probe() -> CustomComponent {
    CustomComponent::new("text", json!({ "content": "Probe", "color": "gray", "size": null, "weight": null, "badge": false }))
        .key("probe")
        .method(
            "inspect",
            |context: Context, _: Value| async move { description(&context) },
        )
        .method("readonly", |context: Context, _: Value| async move {
            context.replace_subject(SubjectPost {
                id: "read".to_owned(),
                ..Default::default()
            })
        })
        .method("wrong", |context: Context, _: Value| async move {
            context.subject::<SubjectUser>()?;
            Ok(())
        })
        .write_method("replace", |context: Context, _: Value| async move {
            context.replace_subject(SubjectPost {
                id: "written".to_owned(),
                title: "From a method".to_owned(),
                ..Default::default()
            })?;
            description(&context)
        })
        .write_method("switch", |context: Context, _: Value| async move {
            context.set("headline", "second");
            Ok(())
        })
        .write_method("change", |context: Context, _: Value| async move {
            context.set("headline", "changed");
            context.replace_subject(SubjectPost {
                id: "written".to_owned(),
                title: "From a method".to_owned(),
                ..Default::default()
            })?;
            description(&context)
        })
        .write_method("overflow", |context: Context, _: Value| async move {
            context.set("rows", json!(["a", "b"]));
            context.replace_subject(SubjectPost {
                id: "rejected".to_owned(),
                title: "Too many items".to_owned(),
                ..Default::default()
            })
        })
}

fn methods(subject: Subject) -> Form {
    let selected = Subject::of::<SubjectPost>().resolve_using(|context: Context| async move {
        Ok(SubjectPost {
            id: context.get_string("headline").unwrap_or_default(),
            title: "Selected".to_owned(),
            ..Default::default()
        })
    });
    Form::new("methods").subject(subject).schema([
        Component::from(TextInput::new("headline").attribute(SubjectPost::title)),
        probe().into(),
        Text::new("")
            .content(|context: Context| async move {
                Ok(format!(
                    "{}|{}",
                    description(&context)?,
                    context.get_string("headline").unwrap_or_default()
                ))
            })
            .into(),
        Select::new("lookup")
            .search_options_using(|context: Context, _: String| async move {
                Ok(vec![SelectOption::new("0", description(&context)?)])
            })
            .resolve_options_using(|context: Context, _: Vec<String>| async move {
                Ok(vec![SelectOption::new("0", description(&context)?)])
            })
            .disable_option_when(|context: Context, value, label| async move {
                Ok(value != "0" || label != description(&context)?)
            })
            .into(),
        Section::new("Selected")
            .key("selected")
            .subject(selected)
            .schema([snapshot()])
            .into(),
    ])
}

fn nested(subject: Subject) -> Form {
    Form::new("nested").max_items(1).schema([
        Component::from(TextInput::new("headline")),
        Section::new("Parent")
            .key("parent")
            .subject(subject.clone())
            .schema([Section::new("Nested")
                .key("scope")
                .subject(subject)
                .schema([Component::from(probe()), snapshot().into()])])
            .into(),
        Repeater::new("rows").schema([TextInput::new("name")]).into(),
    ])
}

fn roles() -> Form {
    let shared = Subject::of::<SubjectPost>();
    Form::new("roles").schema([
        Component::from(TextInput::new("headline")),
        Section::new("Dynamic")
            .schema(move |context: Context| {
                let shared = shared.clone();
                async move {
                    Ok(vec![
                        Section::new("Role")
                            .key(context.get_string("headline").unwrap_or_default())
                            .schema([Section::new("Scope")
                                .key("scope")
                                .subject(shared)
                                .schema([Component::from(probe()), snapshot().into()])])
                            .into(),
                    ])
                }
            })
            .into(),
    ])
}
