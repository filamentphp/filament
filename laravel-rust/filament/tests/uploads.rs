//! Component uploads and the operations available to a custom field's submit handler.

use crate::common;
#[cfg(feature = "s3")]
#[path = "uploads/multipart.rs"]
mod multipart;

use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{
    BoxFuture, Field, FieldBase, FileUpload, Form, Repeater, ResolvedField, TextInput,
};
use filament::props::Props;
use filament::schemas::{CustomComponent, Method, Section};
use filament::{Context, Page, Panel, Schema, Upload, UploadFile};
use laravel::config::filesystems::{ReadThroughDisk, S3Disk};
use laravel::http::client::Attachment;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};
use laravel::http::{Next, Request, Response, middleware};
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use serde::Deserialize;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

const TARGET: &str = "settings.attachment";
// A PNG signature padded to one kilobyte, the smallest size limit.
const PNG: &[u8] = &{
    let mut bytes = [0; 1024];
    let signature = b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR";
    let mut index = 0;
    while index < signature.len() {
        bytes[index] = signature[index];
        index += 1;
    }
    bytes
};

fn upload(name: &str) -> Upload {
    Upload::new(name)
        .scope_using(
            |context| async move { Ok(context.request().header("x-owner").map(str::to_owned)) },
        )
        .accepted_file_types(["image/png"])
        .max_size(1)
        .directory("uploads")
}

fn panel(id: &str, policies: impl IntoIterator<Item = Upload>) -> Panel {
    let mut fields = Vec::new();
    for (index, policy) in policies.into_iter().enumerate() {
        if index == 0 {
            fields.push(FileUpload::new("attachment").upload(policy.clone()));
            fields.push(FileUpload::new("sibling").upload(policy));
        } else {
            fields.push(FileUpload::new(format!("other{index}")).upload(policy));
        }
    }
    let form = Form::new("settings").schema(fields);
    Panel::new(id).pages([
        Page::new("settings").content([form.clone()]),
        Page::new("another").content([form]),
    ])
}

fn intake(app: &Application) -> TestRequest {
    app.post(METHODS)
        .header("x-filament-upload", "upload")
        .form([("component", TARGET)])
}

fn metadata(app: &Application, reference: impl serde::Serialize) -> TestRequest {
    app.post(METHODS)
        .header("x-filament-upload", "metadata")
        .json(json!({"component": TARGET, "reference": reference}))
}

async fn receive(app: &Application) -> String {
    let response = intake(app)
        .header("x-owner", "member")
        .attach(
            "file",
            Attachment::from_data(PNG, "../unsafe.php").mime("text/plain"),
        )
        .await;
    let body = response.assert_status(201).json();
    let reference = body["reference"].as_str().expect("reference");
    assert!(reference.starts_with("tmp:"));
    assert_eq!(
        body,
        json!({ "reference": reference, "size": PNG.len(), "mimeType": "image/png" })
    );
    reference.to_owned()
}

#[laravel::test]
async fn uploads_only_resolve_for_the_ordinary_form_on_a_mixed_page() {
    let direct = Form::new("direct")
        .submit_directly(true)
        .schema([TextInput::new("attachment")]);
    let settings =
        Form::new("settings").schema([FileUpload::new("attachment").upload(upload("documents"))]);
    let app = common::app([
        Panel::new("admin").pages([Page::new("settings").content([direct, settings])])
    ]);
    app.scope(async || {
        storage::fake("local").expect("local");
        app.post(METHODS)
            .header("x-filament-upload", "upload")
            .header("x-owner", "member")
            .form([("component", "direct.attachment"), ("form", "direct")])
            .attach("file", Attachment::from_data(PNG, "file.png"))
            .await
            .assert_not_found();
        receive(&app).await;
    })
    .await;
}

#[laravel::test]
async fn direct_forms_reject_uploads_on_dynamically_resolved_editors() {
    let section = Section::new("Brief").schema(|_: Context| async {
        Ok([CustomComponent::new("editor", ())
            .key("body")
            .upload(upload("documents"))])
    });
    let form = Form::new("settings")
        .submit_directly(true)
        .schema([section]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([form])])]);
    app.get(PAGE).await.assert_server_error();
    app.post(METHODS)
        .header("X-Filament-Form", "settings")
        .json(json!({}))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn only_an_authorized_upload_writes_a_temporary_file_under_a_generated_key() {
    let app = common::app([panel("admin", [upload("documents")])]);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        let request =
            || intake(&app).attach("file", Attachment::from_data(PNG, "clientReceipt.php"));
        request().await.assert_status(403).assert_dont_see("tmp:");
        assert!(
            disk.all_files("")
                .try_next()
                .await
                .expect("files")
                .is_none()
        );

        request()
            .header("x-owner", "member")
            .await
            .assert_status(201);
        let files: Vec<_> = disk.all_files("").try_collect().await.expect("files");
        assert_eq!(files.len(), 1);
        let key = files[0]
            .strip_prefix("filament-uploads/documents/")
            .and_then(|name| name.strip_suffix(".png"))
            .expect("temporary key");
        assert_eq!(key.len(), 40);
        assert!(!key.contains("clientReceipt"));
        assert!(key.bytes().all(|byte| byte.is_ascii_alphanumeric()));
        disk.assert_contents(&files[0], PNG).await;
    })
    .await;
}

#[laravel::test]
async fn references_are_bound_to_the_panel_upload_owner_and_expiry() {
    let app = common::app([
        panel("admin", [upload("documents"), upload("photos")]),
        panel("staff", [upload("documents")]),
    ]);
    app.scope(async || storage::fake("local"))
        .await
        .expect("fake disk");
    app.freeze_second();
    let reference = receive(&app).await;
    assert_ne!(reference, receive(&app).await);
    for (url, component, owner) in [
        (METHODS, TARGET, "other"),
        ("/staff/settings", TARGET, "member"),
        ("/admin/another", TARGET, "member"),
        (METHODS, "settings.sibling", "member"),
        (METHODS, "settings.other1", "member"),
    ] {
        app.post(url)
            .header("x-filament-upload", "metadata")
            .header("x-owner", owner)
            .json(json!({"component": component, "reference": reference, "scope": "member"}))
            .await
            .assert_status(404);
    }
    metadata(&app, &reference).await.assert_status(403);
    metadata(&app, format!("{reference}more"))
        .header("x-owner", "member")
        .await
        .assert_status(404);

    app.travel(Duration::from_secs(3599));
    let response = metadata(&app, &reference).header("x-owner", "member").await;
    assert_eq!(
        response.assert_ok().json(),
        json!({ "reference": reference, "size": PNG.len(), "mimeType": "image/png" })
    );
    app.travel(Duration::from_secs(1));
    metadata(&app, &reference)
        .header("x-owner", "member")
        .await
        .assert_status(404);
}

#[derive(Clone, Debug)]
struct Editor {
    field: FieldBase,
    attachments: Upload,
}

filament::field_builders!(Editor);

impl Field for Editor {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let policy = context.current_upload()?.definition();
            Ok(Props::new().insert(
                "fileAttachments",
                json!({
                    "acceptedFileTypes": policy.file_types(),
                    "minSize": policy.size_minimum(),
                    "maxSize": policy.size_limit(),
                    "direct": policy.is_direct(),
                    "chunkSize": policy.chunk_size_kilobytes(),
                }),
            ))
        })
    }

    fn upload_policy(&self) -> Option<&Upload> {
        Some(&self.attachments)
    }

    fn validates_protected_state(&self) -> bool {
        true
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        _: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let Some(id) = value["id"].as_str() else {
                return Ok(Some("Missing image.".into()));
            };
            match context.current_upload()?.inspect(id).await {
                Ok(_) => Ok(None),
                Err(error) if matches!(error.status().as_u16(), 403 | 404 | 422) => {
                    Ok(Some("Invalid image.".into()))
                }
                Err(error) => Err(error),
            }
        })
    }

    fn submit_value<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(value["id"].clone()) })
    }

    fn save_file_attachments<'a>(
        &'a self,
        context: &'a Context,
        value: Value,
    ) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let id = value.as_str().expect("converted image ID");
            if id.starts_with("tmp:") {
                context.current_upload()?.store(id).await?;
                return Ok(json!("saved"));
            }
            Ok(value)
        })
    }
}

#[laravel::test]
async fn custom_fields_validate_attachments_in_drafts_but_only_store_them_on_save() {
    let submitted = common::Submitted::default();
    let draft = common::Submitted::default();
    let editor = Editor {
        field: FieldBase::new("editor", "attachment"),
        attachments: upload("documents")
            .for_attachments()
            .accepted_file_types(["image/png", "application/pdf", "image/svg+xml"])
            .min_size(1)
            .max_size(2048)
            .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("photo".into()) })
            .resolve_existing_using(|_, id| async move {
                Ok((id == "saved").then(|| "uploads/photo.png".to_owned()))
            }),
    }
    .submit_using(|_, value| async move { Ok(json!({"photo":value})) });
    let preview = Action::new("preview")
        .validate_parent_form(true)
        .action(Method::write(|context, _: Value| async move {
            Ok(context.parent_data().cloned())
        }));
    let page = Page::new("settings").content((
        submitted.form().schema((editor.clone(), preview)),
        Action::new("draft").schema([draft.form().schema([editor])]),
    ));
    let app = common::app([Panel::new("admin").pages([page])]);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        app.get(PAGE).await.assert_inertia().equals(
            "page.schema.0.schema.0.props.fileAttachments",
            json!({"acceptedFileTypes":["image/png"], "minSize":1, "maxSize":2048, "direct":false, "chunkSize":null}),
        );
        let reference = receive(&app).await;
        let state = json!({"attachment":{"id":reference}});
        let request = || app.post(METHODS).header("x-owner", "member");
        let mut action = common::call("settings.preview", "action", json!({}), state.clone());
        action["form"] = json!("settings");
        request()
            .json(action)
            .await
            .assert_ok()
            .assert_json_path("result.attachment.photo", reference.clone());
        assert_eq!(submitted.get(), None);
        disk.assert_missing("uploads/photo.png").await;

        request()
            .json(common::submit(state))
            .await
            .assert_submitted();
        disk.assert_contents("uploads/photo.png", PNG).await;
        assert_eq!(
            submitted.get(),
            Some(json!({"attachment":{"photo":"saved"}}))
        );

        let modal = |id: &str| {
            request().json(json!({
                "component":"draft", "method":"surface",
                "arguments":{"surface":"modal", "key":"modal", "request":{
                    "component":"settings", "method":"submit", "arguments":{},
                    "state":{"attachment":{"id":id}}
                }}
            }))
        };
        for denied in [&reference[..], "uploads/photo.png"] {
            modal(denied)
                .await
                .assert_ok()
                .assert_json_path("result.errors.attachment", "Invalid image.");
        }
        assert_eq!(draft.get(), None);
        modal("saved").await.assert_ok();
        assert_eq!(draft.get(), submitted.get());
    })
    .await;
}

#[laravel::test]
async fn custom_fields_use_their_keys_and_respect_visibility_and_disabling_throughout_the_page() {
    let editor = Editor {
        field: FieldBase::new("editor", "body"),
        attachments: upload("documents").resolve_existing_using(|_, reference| async move {
            Ok((reference == "saved").then(|| "saved.png".to_owned()))
        }),
    }
    .key("attachment");
    let form = Form::new("settings").schema((
        editor.clone(),
        TextInput::new("plain"),
        Section::new("Private")
            .hidden(true)
            .schema([editor.clone().key("hidden")]),
        Section::new("Locked")
            .disabled(true)
            .schema([editor.key("disabled")]),
    ));
    let app = common::app([Panel::new("admin").pages([
        Page::new("settings").content([form.clone()]),
        Page::new("locked").content([Section::new("Locked").disabled(true).schema([form.clone()])]),
        Page::new("private").content([Section::new("Private").hidden(true).schema([form])]),
    ])]);
    app.scope(async || {
        storage::fake("local")
            .expect("disk")
            .put("saved.png", PNG)
            .await
            .expect("existing file");
    })
    .await;
    app.get(PAGE).await.assert_ok();
    for (url, component, write, read) in [
        (METHODS, TARGET, 201, 200),
        (METHODS, "settings.body", 404, 404),
        (METHODS, "settings.plain", 404, 404),
        (METHODS, "settings.hidden", 404, 404),
        (METHODS, "settings.disabled", 403, 200),
        ("/admin/locked", TARGET, 403, 200),
        ("/admin/private", TARGET, 404, 404),
    ] {
        let request = app.post(url).header("x-owner", "member");
        request
            .clone()
            .header("x-filament-upload", "upload")
            .form([("component", component)])
            .attach("file", Attachment::from_data(PNG, "receipt.png"))
            .await
            .assert_status(write);
        request
            .header("x-filament-upload", "metadata")
            .json(json!({"component":component, "reference":"saved"}))
            .await
            .assert_status(read);
    }
    app.post("/admin/locked")
        .header("x-filament-upload", "metadata")
        .json(json!({"component":TARGET, "reference":"saved"}))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn the_explicit_form_selects_dynamic_children_and_scopes_references_even_when_keys_overlap() {
    let editor = |key: &str, owner: &'static str| {
        CustomComponent::new("editor", ())
            .key(key)
            .upload(upload("documents"))
            .method("owner", move |_, _: Value| async move { Ok(owner) })
    };
    let dynamic = Section::new("Current").schema(move |_: Context| async move {
        Ok(Schema::new([editor("archive.body", "current")]))
    });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        Form::new("settings").schema([dynamic]),
        Form::new("settings.archive").schema([editor("body", "archive")]),
        editor("settings.banner", "page"),
    ))])]);
    app.scope(async || storage::fake("local"))
        .await
        .expect("local");
    let component = "settings.archive.body";
    let request = app.post(METHODS).header("x-owner", "member");
    for (form, expected) in [
        ("settings", "current"),
        ("settings.archive", "archive"),
        ("", "archive"),
    ] {
        request
            .clone()
            .json(json!({"form":form,"component":component,"method":"owner"}))
            .await
            .assert_ok()
            .assert_json_path("result", expected);
    }
    request
        .clone()
        .json(json!({"component":"settings.banner","method":"owner"}))
        .await
        .assert_ok()
        .assert_json_path("result", "page");
    for (form, target) in [
        ("settings", "settings.banner"),
        ("settings.archive", "settings.banner"),
        ("settings.banner", "settings.banner"),
        ("missing", component),
    ] {
        request
            .clone()
            .json(json!({"form":form,"component":target,"method":"owner"}))
            .await
            .assert_not_found();
        request
            .clone()
            .header("x-filament-upload", "upload")
            .form([("form", form), ("component", target)])
            .attach("file", Attachment::from_data(PNG, "receipt.png"))
            .await
            .assert_not_found();
    }
    let response = request
        .clone()
        .header("x-filament-upload", "upload")
        .form([("form", "settings"), ("component", component)])
        .attach("file", Attachment::from_data(PNG, "receipt.png"))
        .await;
    let reference = &response.assert_status(201).json()["reference"];
    for (form, status) in [("settings", 200), ("settings.archive", 404), ("", 404)] {
        request
            .clone()
            .header("x-filament-upload", "metadata")
            .json(json!({"form":form,"component":component,"reference":reference}))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn uploads_resolve_protected_row_state_without_hooks_and_bind_the_reference_to_one_item() {
    let submitted = Arc::new(AtomicUsize::new(0));
    let writes = Arc::clone(&submitted);
    let rows = Repeater::new("rows").schema(|_: Context| async move {
        let policy = upload("documents")
            .scope_using(|context| async move {
                assert_eq!(context.subject::<Value>()?.expect("subject")["id"], 42);
                assert_eq!(context.get("owner"), "server");
                assert_eq!(context.get("title"), "Draft");
                let index = context.item_index().expect("item index");
                assert_eq!(context.item_key(), Some(["first", "second"][index]));
                context.set("title", "private callback change");
                Ok(Some("member".to_owned()))
            })
            .accept_using(|context, _, _| async move {
                assert_eq!(context.get("title"), "Draft");
                assert_eq!(context.item_key(), Some("second"));
                Ok(true)
            });
        Ok(Schema::new((
            TextInput::new("owner").disabled(true).default("server"),
            TextInput::new("title")
                .after_state_updated(|_: Context| async { panic!("unexpected update") }),
            Section::new("File")
                .hidden(state("title").is("Hidden"))
                .schema([FileUpload::new("receipt")
                    .upload(policy)
                    .store_files(false)
                    .submit_using(|context, value| async move {
                        let Some(reference) = value.as_str() else {
                            return Ok(Value::Null);
                        };
                        let path = context.current_upload()?.store(reference).await?;
                        Ok(Value::String(path))
                    })]),
        )))
    });
    let form = Form::new("settings")
        .subject(json!({"id":42}))
        .schema((rows, TextInput::new("name").required(true)))
        .submit_using(move |_, values: Value| {
            writes.fetch_add(1, Ordering::SeqCst);
            async move {
                let path = values["rows"][1]["receipt"].as_str().expect("receipt");
                assert!(path.starts_with("uploads/"));
                assert!(storage::disk("local")?.exists(path).await?);
                Ok(())
            }
        });
    let app = common::app([Panel::new("admin")
        .middleware(TrimStrings::default())
        .middleware(ConvertEmptyStringsToNull::default())
        .pages([Page::new("settings").content([form])])]);
    let disk = app
        .scope(async || storage::fake("local").expect("local"))
        .await;
    let mut state = json!({"rows":["first", "second"], "rows.first.title":"  Draft  ", "rows.second.title":"  Draft  ", "rows.second.owner":"forged"});
    let component = "settings.rows.second.receipt";
    let response = app
        .post(METHODS)
        .header("x-filament-upload", "upload")
        .form([("component", component), ("state", &state.to_string())])
        .attach("file", Attachment::from_data(PNG, "receipt.png"))
        .await;
    let reference = &response.assert_status(201).json()["reference"];
    let lookup = |target, state: &Value| {
        app.post(METHODS)
            .header("x-filament-upload", "metadata")
            .json(json!({"component":target,"reference":reference,"state":state}))
    };
    lookup(component, &state).await.assert_ok();
    lookup("settings.rows.first.receipt", &state)
        .await
        .assert_not_found();
    lookup(component, &json!({})).await.assert_not_found();
    state["rows.second.title"] = json!("  Hidden  ");
    lookup(component, &state).await.assert_not_found();
    assert_eq!(submitted.load(Ordering::SeqCst), 0);
    state["rows.second.title"] = json!("  Draft  ");
    state["rows.second.receipt"] = reference.clone();
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_errors(&["name"]);
    let stored = app
        .scope(async || disk.directory_exists("uploads").await)
        .await;
    assert!(!stored.expect("permanent directory"));
    state["name"] = json!("Expense");
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(submitted.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn upload_state_must_be_an_object_within_method_limits_on_both_transports() {
    let app = common::app([panel("admin", [upload("documents")])]);
    let deep = (0..65).fold(json!(null), |value, _| json!({"nested": value}));
    for (state, status) in [
        (json!([]), 422),
        (json!(null), 422),
        (json!({"items": vec![0; 1000]}), 413),
        (json!({"text":"x".repeat(512 * 1024)}), 413),
        (deep, 400),
    ] {
        app.post(METHODS)
            .header("x-filament-upload", "metadata")
            .json(json!({"component":TARGET, "state":state, "reference":"saved"}))
            .await
            .assert_status(status);
        app.post(METHODS)
            .header("x-filament-upload", "upload")
            .form([("component", TARGET), ("state", &state.to_string())])
            .attach("file", Attachment::from_data(PNG, "receipt.png"))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn the_minimum_applies_to_intake_and_every_read_of_temporary_and_existing_files() {
    let saved = Saved::default();
    let app = saved.app(
        upload("documents")
            .min_size(1)
            .resolve_existing_using(|_, _| async { Ok(Some("existing.png".to_owned())) }),
    );
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let short = &PNG[..8];
        intake(&app)
            .header("x-owner", "member")
            .attach("file", Attachment::from_data(short, "receipt.png"))
            .await
            .assert_status(422);
        let reference = receive(&app).await;
        let path = disk
            .all_files("filament-uploads/documents")
            .try_next()
            .await
            .expect("files")
            .expect("temporary file");
        disk.put(&path, short)
            .await
            .expect("truncate temporary file");
        disk.put("existing.png", short)
            .await
            .expect("short existing file");
        assert_unavailable(&app, &reference).await;
        assert_unavailable(&app, "existing").await;
        assert_eq!(saved.paths(), Vec::<String>::new());
    })
    .await;
}

#[laravel::test]
async fn disabled_and_unknown_upload_operations_are_unavailable() {
    let documents = upload("documents").temporary_disk("s3").direct(true);
    let app = s3_app([panel("admin", [documents])]);
    for operation in [
        "start",
        "sign-part",
        "complete",
        "abort",
        "assemble",
        "unknown",
    ] {
        app.post(METHODS)
            .header("x-filament-upload", operation)
            .json(json!({"component":TARGET}))
            .await
            .assert_not_found();
    }
    for operation in ["part", "unknown"] {
        app.post(METHODS)
            .header("x-filament-upload", operation)
            .header("x-owner", "member")
            .form([("component", TARGET)])
            .attach("file", Attachment::from_data(PNG, "part"))
            .await
            .assert_not_found();
    }
}

fn s3_app(panels: impl IntoIterator<Item = Panel> + 'static) -> Application {
    common::configure(panels)
        .with_config(|config, _| {
            config
                .filesystems
                .add_disk("s3", S3Disk::new("private", "us-east-1"));
        })
        .create()
}

async fn sign(app: &Application, url: &str, size: usize) -> (String, String) {
    let response = app
        .post(url)
        .header("x-owner", "member")
        .header("x-filament-upload", "sign")
        .json(json!({ "component": TARGET, "size": size }))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(body["headers"], json!({}));
    let ticket = body["ticket"].as_str().expect("ticket");
    assert_ne!(ticket, "");
    // The Laravel storage fake returns an application URL under the disk's name.
    let (path, query) = body["url"]
        .as_str()
        .expect("url")
        .split_once("/s3/")
        .expect("disk")
        .1
        .split_once('?')
        .expect("query");
    assert!(path.starts_with("filament-uploads/staging/"));
    let expires = laravel::now().timestamp().as_second() + 300;
    assert_eq!(query, format!("expires={expires}&operation=upload"));
    (ticket.to_owned(), path.to_owned())
}

#[laravel::test]
async fn a_private_s3_disk_supports_multipart_without_enabling_direct_uploads() {
    let app = s3_app([panel(
        "admin",
        [
            upload("documents").temporary_disk("s3"),
            upload("photos").direct(true).direct(false),
        ],
    )]);
    app.scope(async || {
        let disk = storage::fake("s3").expect("s3");
        for component in [TARGET, "settings.other1"] {
            for operation in ["sign", "finish"] {
                app.post(METHODS)
                    .header("x-filament-upload", operation)
                    .json(json!({"component":component}))
                    .await
                    .assert_status(404);
            }
        }
        let reference = receive(&app).await;
        let path = disk
            .all_files("filament-uploads/documents")
            .try_next()
            .await
            .expect("files")
            .expect("file");
        disk.assert_contents(&path, PNG).await;
        metadata(&app, &reference)
            .header("x-owner", "member")
            .await
            .assert_ok()
            .assert_header("x-ratelimit-limit", "60");
    })
    .await;
}

#[laravel::test]
async fn finishing_copies_only_the_checked_bytes_to_a_fresh_temporary_key() {
    let saved = Saved::default();
    let documents = upload("documents")
        .direct(true)
        .temporary_disk("s3")
        .scope_using(|context| async move {
            assert_eq!(context.request().uri().query(), Some("record=42"));
            Ok(Some("member:42".to_owned()))
        })
        .accept_using(|_, bytes, mime_type| async move {
            assert_eq!(mime_type, "image/png");
            let disk = storage::disk("s3")?;
            let path = disk
                .all_files("filament-uploads/staging")
                .try_next()
                .await?
                .expect("staged file");
            disk.put(&path, "replayed PUT").await?;
            Ok(bytes.as_ref() == PNG)
        })
        .preview_url_using(|_, file| async move {
            assert_eq!(file.disk, "s3");
            assert!(file.path.starts_with("filament-uploads/documents/"));
            let disk = storage::disk(&file.disk)?;
            assert_eq!(
                disk.mime_type(&file.path).await?.as_deref(),
                Some("image/png")
            );
            Ok(Some("/preview".to_owned()))
        })
        .thumbnail_url_using(|_, file| async move {
            assert!(file.is_temporary());
            Ok(Some("/thumbnail".to_owned()))
        });
    let app = s3_app([Panel::new("admin").pages([saved.page(documents)])]);
    app.freeze_second();
    app.scope(async || {
        let disk = storage::fake("s3").expect("s3");
        let local = storage::fake("local").expect("local");
        let url = "/admin/settings?record=42";
        let (ticket, staging) = sign(&app, url, PNG.len()).await;
        disk.put(&staging, PNG).await.expect("PUT");
        let response = app
            .post(url)
            .header("x-filament-upload", "finish")
            .json(json!({ "component": TARGET, "ticket": ticket }))
            .await;
        let body = response
            .assert_status(201)
            .assert_header("x-ratelimit-limit", "60")
            .json();
        let reference = body["reference"].as_str().expect("reference");
        assert!(reference.starts_with("tmp:"));
        assert_eq!(
            body,
            json!({
                "reference": reference, "size": PNG.len(),
                "mimeType": "image/png", "previewUrl": "/preview",
                "thumbnailUrl": "/thumbnail",
            })
        );
        let temporary = disk
            .all_files("filament-uploads/documents")
            .try_next()
            .await
            .expect("files")
            .expect("file");
        disk.assert_contents(&temporary, PNG).await;
        disk.assert_contents(&staging, "replayed PUT").await;

        let state = json!({ "reference": reference });
        let metadata = app
            .post(url)
            .header("x-filament-upload", "metadata")
            .json(json!({"component":TARGET,"reference":reference}))
            .await;
        assert_eq!(metadata.assert_ok().json(), body);
        app.post(format!("{METHODS}?record=42"))
            .json(common::submit(state))
            .await
            .assert_submitted();
        local.assert_contents(&saved.paths()[0], PNG).await;
    })
    .await;
}

#[laravel::test]
async fn a_ticket_is_bound_to_the_authorized_scope_panel_upload_and_five_minute_lifetime() {
    let direct = |name| upload(name).temporary_disk("s3").direct(true);
    let app = s3_app([
        panel(
            "admin",
            [
                direct("documents")
                    .disk("s3")
                    .resolve_existing_using(|_, reference| async move {
                        assert!(reference.starts_with("filament-uploads/staging/"));
                        Ok(Some(reference))
                    }),
                direct("photos"),
            ],
        ),
        panel("staff", [direct("documents")]),
    ]);
    app.freeze_second();
    app.scope(async || {
        let disk = storage::fake("s3").expect("s3");
        let (ticket, staging) = sign(&app, METHODS, PNG.len()).await;
        let finish = |url, component| {
            app.post(url)
                .header("x-filament-upload", "finish")
                .json(json!({"component": component, "ticket": ticket}))
        };
        finish(METHODS, TARGET)
            .header("x-owner", "member")
            .await
            .assert_status(404);
        disk.put(&staging, PNG).await.expect("PUT");
        finish(METHODS, TARGET).await.assert_status(403);
        for (url, component, owner) in [
            (METHODS, TARGET, "other"),
            (METHODS, "settings.other1", "member"),
            (METHODS, "settings.sibling", "member"),
            ("/admin/another", TARGET, "member"),
            ("/staff/settings", TARGET, "member"),
        ] {
            finish(url, component)
                .header("x-owner", owner)
                .await
                .assert_status(404);
        }
        let token = ticket.strip_prefix("stage:").expect("staging ticket");
        for reference in [format!("tmp:{token}"), ticket.clone(), staging] {
            metadata(&app, reference)
                .header("x-owner", "member")
                .await
                .assert_status(404);
        }
        app.travel(Duration::from_secs(299));
        finish(METHODS, TARGET)
            .header("x-owner", "member")
            .await
            .assert_status(201);
        app.travel(Duration::from_secs(1));
        finish(METHODS, TARGET)
            .header("x-owner", "member")
            .await
            .assert_status(404);
    })
    .await;
}

#[laravel::test]
async fn direct_uploads_check_the_declaration_the_staged_size_and_the_contents_before_intake() {
    let documents = upload("documents")
        .temporary_disk("s3")
        .direct(true)
        .accept_using(|_, bytes, _| async move { Ok(bytes.as_ref() == PNG) });
    let app = s3_app([panel("admin", [documents])]);
    app.freeze_second();
    app.scope(async || {
        let disk = storage::fake("s3").expect("s3");
        let request = |operation| app.post(METHODS).header("x-filament-upload", operation);
        request("sign")
            .json(json!({ "component":TARGET, "size": PNG.len() }))
            .await
            .assert_status(403);
        for operation in ["sign", "finish"] {
            request(operation)
                .header("x-owner", "member")
                .header("content-type", "application/json")
                .body("{")
                .await
                .assert_status(422);
        }
        for size in [json!(0), json!(-1), json!(1.5), json!("4"), json!(null)] {
            request("sign")
                .header("x-owner", "member")
                .json(json!({ "component":TARGET,"size": size }))
                .await
                .assert_status(422);
        }
        request("sign")
            .header("x-owner", "member")
            .json(json!({ "component":TARGET,"size": PNG.len() + 1 }))
            .await
            .assert_status(413);
        let finish = |ticket| {
            request("finish")
                .header("x-owner", "member")
                .json(json!({"component":TARGET,"ticket":ticket}))
        };
        for ticket in [json!(null), json!(1), json!(" ")] {
            finish(ticket).await.assert_status(422);
        }
        finish(json!("invalid")).await.assert_status(404);
        let (ticket, staging) = sign(&app, METHODS, PNG.len()).await;
        let mut rejected = PNG.to_vec();
        rejected[PNG.len() - 1] = 1;
        for (bytes, status) in [
            (PNG.repeat(2), 413),
            (PNG[..8].to_vec(), 422),
            (vec![0; PNG.len()], 422),
            (rejected, 422),
        ] {
            disk.put(&staging, bytes).await.expect("PUT");
            finish(json!(ticket))
                .await
                .assert_status(status)
                .assert_dont_see("tmp:");
        }
        let files: Vec<_> = disk.all_files("").try_collect().await.expect("files");
        assert_eq!(files, [staging]);
    })
    .await;
}

#[laravel::test]
async fn a_single_signed_upload_must_meet_the_minimum_size() {
    let documents = upload("documents")
        .min_size(1)
        .temporary_disk("s3")
        .direct(true);
    let app = s3_app([panel("admin", [documents])]);
    app.post(METHODS)
        .header("x-owner", "member")
        .header("x-filament-upload", "sign")
        .json(json!({"component":TARGET,"size": PNG.len() - 1}))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn signing_and_metadata_have_separate_budgets_while_completion_and_multipart_share_one() {
    let limited = |name| {
        upload(name)
            .temporary_disk("s3")
            .direct(true)
            .rate_limit(3)
            .rate_limit(1)
            .metadata_rate_limit(1)
            .metadata_rate_limit(2)
    };
    let app = s3_app([
        panel("admin", [limited("documents"), limited("photos")]),
        panel("staff", [limited("documents")]),
    ]);
    app.freeze_second();
    app.scope(async || {
        let disk = storage::fake("s3").expect("s3");
        let (ticket, staging) = sign(&app, METHODS, PNG.len()).await;
        disk.put(&staging, PNG).await.expect("PUT");
        let request = app.post(METHODS).header("x-owner", "member");
        request
            .clone()
            .header("x-filament-upload", "sign")
            .json(json!({ "component":TARGET,"size": 1 }))
            .await
            .assert_status(429);
        let completed = request
            .clone()
            .header("x-filament-upload", "finish")
            .json(json!({ "component":TARGET,"ticket": ticket }))
            .await;
        let file = completed
            .assert_status(201)
            .assert_header("x-ratelimit-limit", "1")
            .json();
        let metadata = metadata(&app, &file["reference"]).header("x-owner", "member");
        for _ in 0..2 {
            metadata
                .clone()
                .await
                .assert_ok()
                .assert_header("x-ratelimit-limit", "2");
        }
        metadata.await.assert_status(429);

        let multipart = |url, component| {
            app.post(url)
                .header("x-owner", "member")
                .header("x-filament-upload", "upload")
                .form([("component", component)])
                .attach("file", Attachment::from_data(PNG, "receipt.png"))
        };
        multipart(METHODS, TARGET).await.assert_status(429);
        multipart(METHODS, "settings.sibling")
            .await
            .assert_status(429);
        multipart("/admin/another", TARGET).await.assert_status(429);
        multipart("/admin/settings?record=7", TARGET)
            .await
            .assert_status(429);
        multipart(METHODS, TARGET)
            .with_ip([192, 0, 2, 1])
            .await
            .assert_status(201);
        multipart("/staff/settings", TARGET)
            .await
            .assert_status(201);
        multipart(METHODS, "settings.other1")
            .header("x-filament-upload", "sign")
            .await
            .assert_status(415);
        multipart(METHODS, "settings.other1")
            .await
            .assert_status(201);
        multipart(METHODS, "settings.other1")
            .await
            .assert_status(429);
        app.travel(Duration::from_secs(60));
        multipart(METHODS, TARGET).await.assert_status(201);
    })
    .await;
}

#[derive(Deserialize)]
struct Selection {
    reference: String,
}

#[derive(Clone, Default)]
struct Saved(Arc<Mutex<Vec<String>>>);

impl Saved {
    fn app(&self, documents: Upload) -> Application {
        common::app([Panel::new("admin").pages([self.page(documents)])])
    }

    fn page(&self, documents: Upload) -> Page {
        let paths = self.clone();
        Page::new("settings").content([Form::new("settings")
            .schema((
                TextInput::new("reference"),
                TextInput::new("action"),
                CustomComponent::new("editor", ())
                    .key("attachment")
                    .upload(documents.clone()),
                CustomComponent::new("editor", ())
                    .key("sibling")
                    .upload(documents),
            ))
            .submit_using(move |context, input: Selection| {
                let paths = paths.clone();
                async move {
                    let target = context.request().header("x-target").unwrap_or(TARGET);
                    let upload = context.upload(target)?;
                    let path = match context.get_string("action").as_deref() {
                        Some("process") => {
                            let file = upload.temporary(&input.reference).await?;
                            assert_eq!(file.disk, "local");
                            assert!(file.is_temporary());
                            file.path
                        }
                        Some("read") => {
                            let (file, bytes) = upload.read(&input.reference).await?;
                            assert_eq!(file.reference, input.reference);
                            assert_eq!(file.mime_type, "image/png");
                            assert_eq!(bytes.as_ref(), PNG);
                            return Ok(());
                        }
                        _ => upload.store(&input.reference).await?,
                    };
                    paths.0.lock().expect("paths").push(path);
                    Ok(())
                }
            })])
    }

    fn paths(&self) -> Vec<String> {
        self.0.lock().expect("paths").clone()
    }
}

fn submit(action: &str, mut state: Value) -> Value {
    state["action"] = json!(action);
    common::submit(state)
}

#[laravel::test]
async fn losing_permission_to_edit_the_row_after_lookup_blocks_submission() {
    let saved = Saved::default();
    let editable = Arc::new(AtomicBool::new(true));
    let permission = Arc::clone(&editable);
    let documents = upload("documents").scope_using(move |context| {
        assert_eq!(
            context.get("reference") == "",
            context.request().header("x-filament-upload").is_some()
        );
        assert!(context.item_key().is_none());
        let allowed = permission.load(Ordering::SeqCst);
        async move { Ok(allowed.then(|| "user:7:claim:8:row:3:receipt".to_owned())) }
    });
    let app = saved.app(documents);
    app.scope(async || storage::fake("local"))
        .await
        .expect("local");
    let state = json!({ "reference": receive(&app).await, "editable": true });
    metadata(&app, &state["reference"]).await.assert_ok();

    editable.store(false, Ordering::SeqCst);
    metadata(&app, &state["reference"]).await.assert_status(403);
    for action in ["store", "process"] {
        app.post(METHODS)
            .json(submit(action, state.clone()))
            .await
            .assert_status(403);
    }
    assert_eq!(saved.paths(), Vec::<String>::new());
}

#[laravel::test]
async fn a_failed_temporary_write_returns_no_reference_and_a_retry_can_succeed() {
    let app = common::app([panel("admin", [upload("documents")])]);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        disk.put("filament-uploads", "blocked")
            .await
            .expect("block directory");
        intake(&app)
            .header("x-owner", "member")
            .attach("file", Attachment::from_data(PNG, "receipt.png"))
            .await
            .assert_status(500)
            .assert_dont_see("tmp:")
            .assert_dont_see("filament-uploads/");
        disk.assert_contents("filament-uploads", "blocked").await;
        disk.delete("filament-uploads")
            .await
            .expect("unblock directory");

        let reference = receive(&app).await;
        metadata(&app, &reference)
            .header("x-owner", "member")
            .await
            .assert_ok();
    })
    .await;
}

#[laravel::test]
async fn a_failed_copy_can_be_retried_and_success_keeps_the_temporary_file() {
    let saved = Saved::default();
    let app = saved.app(
        upload("documents")
            .disk(|_| async { Ok("missing".to_owned()) })
            .disk("public")
            .directory(|_| async { Ok("../invalid".to_owned()) })
            .directory("images")
            .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("bad.php".to_owned()) })
            .get_uploaded_file_name_for_storage_using(|_, _| async {
                Ok(format!("logo-{}", laravel::str::random(40)))
            }),
    );
    app.scope(async || {
        let local = storage::fake("local").expect("local");
        let public = storage::fake("public").expect("public");
        let reference = receive(&app).await;
        let state = json!({ "reference": reference });
        let process = submit("process", state.clone());
        let store = common::submit(state);
        for body in [&process, &store] {
            app.post(METHODS)
                .header("x-owner", "member")
                .header("x-target", "settings.sibling")
                .json(body)
                .await
                .assert_status(404);
            app.post(METHODS)
                .header("x-owner", "other")
                .json(body)
                .await
                .assert_status(404);
            app.post(METHODS).json(body).await.assert_status(403);
        }
        assert_eq!(saved.paths(), Vec::<String>::new());
        app.post(METHODS)
            .header("x-owner", "member")
            .json(process)
            .await
            .assert_submitted();
        let temporary = &saved.paths()[0];
        assert!(temporary.starts_with("filament-uploads/documents/"));
        local.assert_contents(temporary, PNG).await;

        public
            .put("images", "blocked")
            .await
            .expect("block directory");
        app.post(METHODS)
            .header("x-owner", "member")
            .json(&store)
            .await
            .assert_status(500)
            .assert_dont_see("images/");
        public.assert_contents("images", "blocked").await;
        public.delete("images").await.expect("unblock directory");
        for _ in 0..2 {
            app.post(METHODS)
                .header("x-owner", "member")
                .json(&store)
                .await
                .assert_submitted();
        }
        let paths = saved.paths();
        assert_ne!(paths[1], paths[2]);
        for path in &paths[1..] {
            let suffix = path
                .strip_prefix("images/logo-")
                .and_then(|name| name.strip_suffix(".png"))
                .expect("configured name");
            assert!(suffix.bytes().all(|byte| byte.is_ascii_alphanumeric()));
            public.assert_contents(path, PNG).await;
        }
        local.assert_contents(temporary, PNG).await;

        local
            .put(temporary, "not an image")
            .await
            .expect("altered file");
        app.post(METHODS)
            .header("x-owner", "member")
            .json(&store)
            .await
            .assert_status(404);
        metadata(&app, &reference)
            .header("x-owner", "member")
            .await
            .assert_status(404);
    })
    .await;
}

#[laravel::test]
async fn permanent_names_use_only_known_extensions_from_the_detected_type() {
    let examples: &[(&[u8], &str, &str)] = &[
        (PNG, "image/png", ".png"),
        (b"\xff\xd8\xff\xe0", "image/jpeg", ".jpg"),
        (b"GIF89a", "image/gif", ".gif"),
        (b"RIFF0000WEBP", "image/webp", ".webp"),
        (b"%PDF-1.7", "application/pdf", ".pdf"),
        (b"BM0000", "image/bmp", ".bmp"),
        (b"\0\0\0\x18ftypavif\0\0\0\0avifmif1", "image/avif", ".avif"),
        (b"\0\0\x01\0\x01\0", "image/vnd.microsoft.icon", ".ico"),
        (b"<html><title>Receipt</title></html>", "text/html", ""),
    ];
    let documents =
        upload("documents").accepted_file_types(examples.iter().map(|example| example.1));
    let saved = Saved::default();
    let app = saved.app(documents);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        for &(bytes, mime_type, extension) in examples {
            let response = intake(&app)
                .header("x-owner", "member")
                .attach(
                    "file",
                    Attachment::from_data(bytes, "receipt.html").mime("text/html"),
                )
                .await;
            let file = response.assert_status(201).json();
            assert_eq!(file["mimeType"], mime_type);
            app.post(METHODS)
                .header("x-owner", "member")
                .json(common::submit(json!({ "reference": file["reference"] })))
                .await
                .assert_submitted();

            let paths = saved.paths();
            let path = paths.last().expect("stored file");
            let random = path
                .strip_prefix("uploads/")
                .and_then(|name| name.strip_suffix(extension))
                .expect("permanent name");
            assert_eq!(random.len(), 40);
            assert!(random.bytes().all(|byte| byte.is_ascii_alphanumeric()));
            disk.assert_contents(path, bytes).await;
            let expected_mime = match extension {
                "" => None,
                ".ico" => Some("image/x-icon"),
                _ => Some(mime_type),
            };
            assert_eq!(
                disk.mime_type(path).await.expect("disk MIME").as_deref(),
                expected_mime
            );
        }
    })
    .await;
}

#[laravel::test]
async fn a_custom_stem_only_names_new_permanent_copies_and_cannot_overwrite_files() {
    let saved = Saved::default();
    let documents = upload("documents")
        .resolve_existing_using(|_, reference| async move {
            Ok((reference == "saved").then(|| "old.png".to_owned()))
        })
        .get_uploaded_file_name_for_storage_using(|_, _| async { panic!("replaced callback") })
        .get_uploaded_file_name_for_storage_using(|context, file| async move {
            assert!(file.is_temporary());
            assert_eq!(context.get("reference"), file.reference);
            assert_eq!(file.size, PNG.len() as u64);
            assert_eq!(file.mime_type, "image/png");
            assert!(file.path.starts_with("filament-uploads/documents/"));
            Ok(context.get_string("action").unwrap_or_default())
        });
    let app = saved.app(documents);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        disk.put("old.png", PNG).await.expect("existing file");
        let reference = receive(&app).await;
        metadata(&app, &reference)
            .header("x-owner", "member")
            .await
            .assert_ok();
        let store = |stem: &str, reference: &str| {
            app.post(METHODS)
                .header("x-owner", "member")
                .json(submit(stem, json!({"reference":reference})))
        };
        store("", "saved").await.assert_submitted();
        for stem in [
            "",
            "../unsafe",
            "a/b",
            "a\\b",
            "a.b",
            "é",
            "_start",
            "a b",
            &"a".repeat(129),
        ] {
            store(stem, &reference).await.assert_status(500);
        }
        assert_eq!(saved.paths(), ["old.png"]);
        let stem = format!("7_{}-x", "a".repeat(124));
        let path = format!("uploads/{stem}.png");
        store(&stem, &reference).await.assert_submitted();
        disk.assert_contents(&path, PNG).await;
        disk.put(&path, "other contents").await.expect("replace");
        store(&stem, &reference).await.assert_status(500);
        disk.assert_contents(&path, b"other contents").await;
        store("1", &reference).await.assert_submitted();
        assert_eq!(saved.paths(), ["old.png", &path, "uploads/1.png"]);
    })
    .await;
}

#[laravel::test]
async fn custom_checks_run_before_intake_and_on_every_read_of_temporary_and_existing_files() {
    let saved = Saved::default();
    let documents = upload("documents")
        .accept_using(|_, _, _| async { Ok(false) })
        .accept_using(|context, bytes, mime_type| async move {
            assert_eq!(
                context.get("reference") == "",
                context.request().header("x-filament-upload").is_some()
            );
            assert_eq!(context.request().header("x-owner"), Some("member"));
            assert_eq!(mime_type, "image/png");
            Ok(bytes.as_ref() == PNG)
        })
        .resolve_existing_using(|_, reference| async move {
            Ok((reference == "receipt").then(|| "existing.png".to_owned()))
        });
    let app = saved.app(documents);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        let altered = &PNG[..8];
        intake(&app)
            .header("x-owner", "member")
            .attach("file", Attachment::from_data(altered, "receipt.png"))
            .await
            .assert_status(422);
        assert!(
            !disk
                .directory_exists("filament-uploads")
                .await
                .expect("temporary directory")
        );

        let reference = receive(&app).await;
        let process = submit("process", json!({ "reference": reference }));
        app.post(METHODS)
            .header("x-owner", "member")
            .json(&process)
            .await
            .assert_submitted();
        let temporary = &saved.paths()[0];
        disk.put("existing.png", PNG).await.expect("existing file");
        for (reference, path) in [
            (reference.as_str(), temporary.as_str()),
            ("receipt", "existing.png"),
        ] {
            let state = json!({ "reference": reference });
            metadata(&app, reference)
                .header("x-owner", "member")
                .await
                .assert_ok();
            app.post(METHODS)
                .header("x-owner", "member")
                .json(submit("read", state))
                .await
                .assert_submitted();
            disk.put(path, altered).await.expect("change contents");
            assert_unavailable(&app, reference).await;
            disk.delete(path).await.expect("remove file");
            assert_unavailable(&app, reference).await;
        }
        assert_eq!(saved.paths(), [temporary.as_str()]);
        assert!(
            !disk
                .directory_exists("uploads")
                .await
                .expect("permanent directory")
        );
    })
    .await;
}

async fn assert_unavailable(app: &Application, reference: &str) {
    let state = json!({ "reference": reference });
    for request in [
        metadata(app, reference),
        app.post(METHODS).json(common::submit(state.clone())),
        app.post(METHODS).json(submit("read", state.clone())),
        app.post(METHODS).json(submit("process", state)),
    ] {
        request
            .header("x-owner", "member")
            .await
            .assert_status(404)
            .assert_dont_see("previewUrl")
            .assert_dont_see("downloadUrl");
    }
}

#[laravel::test]
async fn storing_copies_the_checked_bytes_even_if_the_source_changes_after_inspection() {
    let saved = Saved::default();
    let paths = saved.clone();
    let documents = upload("documents").accept_using(move |_, bytes, _| {
        let temporary = paths.paths().into_iter().next();
        async move {
            if let Some(temporary) = temporary {
                storage::disk("local")?.put(&temporary, "changed").await?;
            }
            Ok(bytes.as_ref() == PNG)
        }
    });
    let app = saved.app(documents);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        let state = json!({ "reference": receive(&app).await });
        for action in ["process", "store"] {
            app.post(METHODS)
                .header("x-owner", "member")
                .json(submit(action, state.clone()))
                .await
                .assert_submitted();
        }
        let paths = saved.paths();
        disk.assert_contents(&paths[0], "changed").await;
        disk.assert_contents(&paths[1], PNG).await;
    })
    .await;
}

#[laravel::test]
async fn storage_settings_use_isolated_context_and_existing_files_follow_the_current_disk() {
    let saved = Saved::default();
    let published = Arc::new(AtomicBool::new(false));
    let current = Arc::clone(&published);
    let documents = upload("documents")
        .disk("missing")
        .disk(move |context: Context| {
            assert_eq!(
                context.get("reference") == "",
                context.request().header("x-filament-upload").is_some()
            );
            context.set("reference", "from disk");
            let disk = if current.load(Ordering::SeqCst) {
                "public"
            } else {
                "local"
            };
            async move { Ok(disk.to_owned()) }
        })
        .directory("../invalid")
        .directory(|context: Context| async move {
            assert!(context.get_string("reference").unwrap().starts_with("tmp:"));
            context.set("reference", "from directory");
            Ok("claims/7".to_owned())
        })
        .get_uploaded_file_name_for_storage_using(|context, _| async move {
            assert!(context.get_string("reference").unwrap().starts_with("tmp:"));
            Ok("receipt-7".to_owned())
        });
    let files = saved.clone();
    let app = saved.app(documents.resolve_existing_using(move |_, reference| {
        let path = files.paths().into_iter().next();
        async move { Ok(path.filter(|_| reference == "receipt")) }
    }));
    app.scope(async || {
        let local = storage::fake("local").expect("local");
        let public = storage::fake("public").expect("public");
        let reference = receive(&app).await;
        published.store(true, Ordering::SeqCst);
        app.post(METHODS)
            .header("x-owner", "member")
            .json(common::submit(json!({ "reference": reference })))
            .await
            .assert_submitted();
        let path = &saved.paths()[0];
        assert!(path.starts_with("claims/7/receipt-"));
        assert_eq!(path.rsplit_once('.').expect("extension").1, "png");
        public.assert_contents(path, PNG).await;
        local.assert_missing(path).await;

        let state = json!({ "reference": "receipt" });
        metadata(&app, "receipt")
            .header("x-owner", "member")
            .await
            .assert_ok();
        published.store(false, Ordering::SeqCst);
        assert_unavailable(&app, "receipt").await;
        published.store(true, Ordering::SeqCst);
        app.post(METHODS)
            .header("x-owner", "member")
            .json(common::submit(state))
            .await
            .assert_submitted();
        assert_eq!(saved.paths(), [path.as_str(), path.as_str()]);
    })
    .await;
}

#[laravel::test]
async fn existing_files_need_permission_and_valid_bytes_before_links_or_submission() {
    let saved = Saved::default();
    let previews = Arc::new(AtomicUsize::new(0));
    let calls = Arc::clone(&previews);
    let documents =
        upload("documents")
            .resolve_existing_using(|context, reference| async move {
                assert!(!reference.starts_with("tmp:"));
                assert_eq!(
                    context.get("reference") == "",
                    context.request().header("x-filament-upload").is_some()
                );
                Ok((context.request().header("x-owner") == Some("member")
                    && reference == "receipt-42")
                    .then(|| "private/receipt.txt".to_owned()))
            })
            .preview_url_using(move |_, file| {
                calls.fetch_add(1, Ordering::SeqCst);
                assert_eq!(file.path, "private/receipt.txt");
                async { Ok(Some("/preview/42".to_owned())) }
            })
            .get_openable_file_url_using(|_, _| async { panic!("replaced open callback") })
            .get_openable_file_url_using(|context, file| async move {
                assert_eq!(context.request().header("x-owner"), Some("member"));
                assert_eq!(file.reference, "receipt-42");
                Ok(Some("/open/42".to_owned()))
            })
            .thumbnail_url_using(|_, _| async { panic!("replaced thumbnail callback") })
            .thumbnail_url_using(|context, file| async move {
                assert_eq!(context.request().header("x-owner"), Some("member"));
                assert_eq!(file.reference, "receipt-42");
                Ok(Some("/thumbnail/42".to_owned()))
            })
            .get_downloadable_file_url_using(|_, _| async { Ok(Some("/download/42".to_owned())) });
    let app = common::app([Panel::new("admin")
        .middleware(TrimStrings::default())
        .middleware(ConvertEmptyStringsToNull::default())
        .pages([saved.page(documents)])]);
    app.scope(async || {
        let disk = storage::fake("local").expect("fake disk");
        let path = "private/receipt.txt";
        disk.put(path, PNG).await.expect("receipt");
        let state = json!({ "reference": "receipt-42" });
        let store = common::submit(state.clone());
        for request in [metadata(&app, "receipt-42"), app.post(METHODS).json(&store)] {
            request
                .header("x-owner", "other")
                .await
                .assert_status(404)
                .assert_dont_see(path);
        }
        for reference in [path, "tmp:malformed", "unknown"] {
            metadata(&app, reference)
                .header("x-owner", "member")
                .await
                .assert_status(404);
        }
        app.post(METHODS)
            .header("x-owner", "member")
            .json(submit("process", state.clone()))
            .await
            .assert_status(404);
        assert_eq!(saved.paths(), Vec::<String>::new());
        assert_eq!(previews.load(Ordering::SeqCst), 0);

        let response = metadata(&app, "receipt-42")
            .header("x-owner", "member")
            .await;
        assert_eq!(
            response.assert_ok().json(),
            json!({
                "reference": "receipt-42", "size": PNG.len(), "mimeType": "image/png",
                "previewUrl": "/preview/42", "thumbnailUrl": "/thumbnail/42",
                "openUrl": "/open/42", "downloadUrl": "/download/42",
            })
        );
        app.post(METHODS)
            .header("x-owner", "member")
            .json(&store)
            .await
            .assert_submitted();
        assert_eq!(saved.paths(), [path]);
        disk.assert_contents(path, PNG).await;
        for contents in [b"plain text".to_vec(), PNG.repeat(2)] {
            disk.put(path, contents).await.expect("invalid bytes");
            metadata(&app, "receipt-42")
                .header("x-owner", "member")
                .await
                .assert_status(404);
        }
        assert_eq!(previews.load(Ordering::SeqCst), 1);
    })
    .await;
}

#[laravel::test]
async fn unsafe_existing_paths_are_unavailable_before_disk_access_or_link_generation() {
    let saved = Saved::default();
    let disk_lookups = Arc::new(AtomicUsize::new(0));
    let lookups = Arc::clone(&disk_lookups);
    let links = Arc::new(AtomicUsize::new(0));
    let calls = Arc::clone(&links);
    let no_link = move |_, file: UploadFile| {
        calls.fetch_add(1, Ordering::SeqCst);
        async move { Ok(file.is_temporary().then(|| " \t\u{feff}".to_owned())) }
    };
    let documents = upload("documents")
        .resolve_existing_using(|_, reference| async move {
            let path = match reference.as_str() {
                "parent" => "../x",
                "absolute" => "/x",
                "empty-segment" => "a//b",
                "backslash" => r"a\b",
                "reserved" => "Filament-Uploads/receipt",
                "receipt" => "a/b",
                _ => panic!("unexpected reference: {reference}"),
            };
            Ok(Some(path.to_owned()))
        })
        .disk(move |_: Context| {
            lookups.fetch_add(1, Ordering::SeqCst);
            async { Ok("local".to_owned()) }
        })
        .preview_url_using(no_link.clone())
        .thumbnail_url_using(no_link.clone())
        .get_downloadable_file_url_using(no_link);
    let app = saved.app(documents);
    app.scope(async || {
        let disk = storage::fake("local").expect("local");
        for path in ["x", "a/b", "Filament-Uploads/receipt"] {
            disk.put(path, PNG).await.expect("existing file");
        }
        for reference in [
            "parent",
            "absolute",
            "empty-segment",
            "backslash",
            "reserved",
        ] {
            assert_unavailable(&app, reference).await;
        }
        assert_eq!(disk_lookups.load(Ordering::SeqCst), 0);
        assert_eq!(links.load(Ordering::SeqCst), 0);
        assert_eq!(saved.paths(), Vec::<String>::new());
        assert!(
            !disk
                .directory_exists("uploads")
                .await
                .expect("permanent directory")
        );

        let state = json!({ "reference": "receipt" });
        let response = metadata(&app, "receipt").header("x-owner", "member").await;
        assert_eq!(
            response.assert_ok().json(),
            json!({ "reference": "receipt", "size": PNG.len(), "mimeType": "image/png" })
        );
        assert_eq!(disk_lookups.load(Ordering::SeqCst), 1);
        assert_eq!(links.load(Ordering::SeqCst), 3);
        receive(&app).await;
        assert_eq!(links.load(Ordering::SeqCst), 6);

        app.post(METHODS)
            .header("x-owner", "member")
            .json(common::submit(state))
            .await
            .assert_submitted();
        assert_eq!(saved.paths(), ["a/b"]);
    })
    .await;
}

#[laravel::test]
async fn metadata_preserves_opaque_ids_despite_input_middleware_and_limits_the_json_body() {
    let documents = upload("documents").resolve_existing_using(|_, reference| async move {
        Ok((reference == " receipt-42 ").then(|| "receipt".to_owned()))
    });
    let app = common::app([panel("admin", [documents])
        .middleware(TrimStrings::default())
        .middleware(ConvertEmptyStringsToNull::default())]);
    app.scope(async || {
        storage::fake("local")
            .expect("fake disk")
            .put("receipt", PNG)
            .await
            .expect("receipt");
    })
    .await;
    metadata(&app, " receipt-42 ")
        .header("x-owner", "member")
        .await
        .assert_ok()
        .assert_json_path("reference", " receipt-42 ");
    for (reference, status) in [
        ("receipt-42".to_owned(), 404),
        ("  ".to_owned(), 422),
        ("x".repeat(64 * 1024), 413),
    ] {
        metadata(&app, reference)
            .header("x-owner", "member")
            .await
            .assert_status(status);
    }
}

// `TestRequest` always sends `Sec-Fetch-Site` and can replace but not remove it.
#[middleware]
async fn omit_blank_fetch_metadata(mut request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("sec-fetch-site") == Some("") {
        request.headers_mut().remove("sec-fetch-site");
    }
    Ok(next.run(request).await)
}

#[laravel::test]
async fn upload_and_metadata_requests_need_same_origin_or_the_session_xsrf_token() {
    let app = common::configure([panel("admin", [upload("documents")])])
        .with_middleware(|middleware, _| {
            middleware.prepend(omit_blank_fetch_metadata);
        })
        .create();
    app.scope(async || storage::fake("local"))
        .await
        .expect("local");
    let page = app.get(PAGE).await;
    // `TestResponse::cookie()` decrypts the value. The browser only percent-decodes it.
    let token = page
        .assert_ok()
        .headers()
        .get_all("set-cookie")
        .iter()
        .filter_map(|header| header.to_str().ok())
        .find_map(|value| value.strip_prefix("XSRF-TOKEN="))
        .expect("XSRF cookie")
        .split(';')
        .next()
        .expect("cookie value")
        .replace("%2F", "/")
        .replace("%3D", "=");

    let request = app
        .post(METHODS)
        .with_cookies_from(&page)
        .header("x-owner", "member");
    let intake = request
        .clone()
        .header("x-filament-upload", "upload")
        .form([("component", TARGET)])
        .attach("file", Attachment::from_data(PNG, "receipt.png"));
    let metadata = request
        .header("x-filament-upload", "metadata")
        .json(json!({ "component":TARGET,"reference": receive(&app).await }));
    for (request, status) in [(intake, 201), (metadata, 200)] {
        request.clone().await.assert_status(status);
        request
            .clone()
            .header("sec-fetch-site", "cross-site")
            .await
            .assert_status(403)
            .assert_header("x-csrf-error", "token-mismatch");

        let without_metadata = request.header("sec-fetch-site", "");
        without_metadata
            .clone()
            .await
            .assert_status(403)
            .assert_header("x-csrf-error", "token-mismatch");
        without_metadata
            .clone()
            .header("x-xsrf-token", "invalid")
            .await
            .assert_status(403)
            .assert_header("x-csrf-error", "token-mismatch");
        without_metadata
            .header("x-xsrf-token", &token)
            .await
            .assert_status(status);
    }
}

#[middleware]
async fn require_pass(request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("x-pass").is_none() {
        return Err(laravel::abort(401));
    }
    Ok(next.run(request).await)
}

#[laravel::test]
async fn the_advertised_route_preserves_query_context_and_uses_panel_middleware_and_its_own_limits()
{
    let app = common::app([Panel::new("admin")
        .path("/")
        .middleware(require_pass)
        .pages([
            Page::new("edit").content([CustomComponent::new("editor", ())
                .key("editor")
                .upload(Upload::new("replaced"))
                .upload(upload("documents"))]),
        ])]);
    let url = "/edit?record=project%2F42";
    app.get("/edit?record=project%2F42")
        .header("x-pass", "1")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.methodsUrl", url);
    app.post("/uploads/documents")
        .header("x-pass", "1")
        .header("x-filament-upload", "metadata")
        .json(json!({"component":"editor"}))
        .await
        .assert_status(404);
    let request = || {
        app.post(url)
            .header("x-filament-upload", "metadata")
            .json(json!({"component":"editor"}))
    };
    request().await.assert_status(401);
    request()
        .header("x-pass", "1")
        .header("sec-fetch-site", "cross-site")
        .await
        .assert_status(403)
        .assert_header("x-csrf-error", "token-mismatch");
    request()
        .header("x-pass", "1")
        .header("x-owner", "member")
        .await
        .assert_status(422);
    for (field, bytes, status) in [
        ("other", PNG.to_vec(), 422),
        ("file", PNG.repeat(2), 422),
        ("file", vec![0; 70_000], 413),
    ] {
        app.post(url)
            .header("x-pass", "1")
            .header("x-owner", "member")
            .header("x-filament-upload", "upload")
            .form([("component", "editor")])
            .attach(field, Attachment::from_data(bytes, "photo.png"))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn an_upload_allows_query_parameters_but_rejects_an_extra_multipart_file() {
    let app = common::app([panel("admin", [upload("documents")])]);
    app.scope(async || storage::fake("local"))
        .await
        .expect("local");
    let request = || {
        app.post("/admin/settings?record=42")
            .header("x-filament-upload", "upload")
            .form([("component", TARGET)])
            .header("x-owner", "member")
            .attach("file", Attachment::from_data(PNG, "receipt.png"))
    };

    request().await.assert_status(201);
    request()
        .attach("other", Attachment::from_data(PNG, "extra.png"))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn dynamic_storage_rejects_invalid_destinations_before_writing_or_promoting_a_file() {
    for (documents, existing_status) in [
        (
            upload("documents").disk(|_| async { Ok("missing".to_owned()) }),
            500,
        ),
        (
            upload("documents").disk(|_| async { Ok("nested".to_owned()) }),
            500,
        ),
        (
            upload("documents").directory(|_| async { Ok("filament-uploads/other".to_owned()) }),
            200,
        ),
        (
            upload("documents").directory(|_| async { Ok("../outside".to_owned()) }),
            200,
        ),
        (
            upload("documents").get_uploaded_file_name_for_storage_using(|_, _| async {
                Ok("bad.php".to_owned())
            }),
            200,
        ),
    ] {
        let saved = Saved::default();
        let documents =
            documents.resolve_existing_using(|_, _| async { Ok(Some("existing.png".to_owned())) });
        let app = common::configure([Panel::new("admin").pages([saved.page(documents)])])
            .with_config(|config, _| {
                config
                    .filesystems
                    .add_disk("promoting", ReadThroughDisk::new("public", "local"))
                    .add_disk(
                        "nested",
                        ReadThroughDisk::new("public", "promoting").without_promotion(),
                    );
            })
            .create();
        app.scope(async || {
            let local = storage::fake("local").expect("local");
            let public = storage::fake("public").expect("public");
            let reference = receive(&app).await;
            app.post(METHODS)
                .header("x-owner", "member")
                .json(common::submit(json!({ "reference": reference })))
                .await
                .assert_status(500);
            assert_eq!(saved.paths(), Vec::<String>::new());
            local.put("existing.png", PNG).await.expect("existing file");
            metadata(&app, "receipt")
                .header("x-owner", "member")
                .await
                .assert_status(existing_status);
            public.assert_missing("existing.png").await;
        })
        .await;
    }
}

#[laravel::test]
async fn storage_settings_cannot_be_browser_expressions() {
    let expression = || when(state("published").is(true), "public", "local");
    for documents in [
        upload("documents").disk(expression()),
        upload("documents").directory(expression()),
    ] {
        let error = common::app([panel("admin", [documents])])
            .boot()
            .await
            .expect_err("expression");
        assert!(error.to_string().contains("not expressions"));
    }
}

#[laravel::test]
async fn resolving_existing_files_requires_side_effect_free_reads_even_on_nested_disks() {
    for disk in ["promoting", "nested", "safe"] {
        let documents = upload("documents")
            .disk(disk)
            .resolve_existing_using(|_, _| async { Ok(None) });
        let app = common::configure([panel("admin", [documents])])
            .with_config(|config, _| {
                config
                    .filesystems
                    .add_disk("promoting", ReadThroughDisk::new("public", "local"))
                    .add_disk(
                        "nested",
                        ReadThroughDisk::new("local", "promoting").without_promotion(),
                    )
                    .add_disk(
                        "safe",
                        ReadThroughDisk::new("local", "public").without_promotion(),
                    );
            })
            .create();
        let result = app.boot().await;
        if disk == "safe" {
            result.expect("reads do not write");
        } else {
            let error = result.expect_err("reads can write").to_string();
            assert!(error.contains("without_promotion()"), "{error}");
        }
    }
}

#[laravel::test]
async fn direct_uploads_require_a_private_s3_disk_and_public_s3_disks_cannot_hold_temporary_files()
{
    let panel = panel(
        "admin",
        [
            upload("direct").direct(true),
            upload("public").temporary_disk("assets"),
            upload("empty").temporary_disk("empty"),
            upload("through").temporary_disk("through"),
        ],
    );
    let app = common::configure([panel])
        .with_config(|config, _| {
            config
                .filesystems
                .add_disk(
                    "assets",
                    S3Disk::new("assets", "us-east-1").public_url("https://assets.example.com"),
                )
                .add_disk("empty", S3Disk::new("", "us-east-1"))
                .add_disk("through", ReadThroughDisk::new("local", "public"));
        })
        .create();
    let error = app.boot().await.expect_err("invalid disks").to_string();
    for name in ["direct", "public", "empty", "through"] {
        assert!(error.contains(&format!("upload \"{name}\"")), "{error}");
    }
}

#[laravel::test]
async fn inconsistent_byte_or_part_limits_stop_the_panel_at_startup() {
    let documents = || upload("documents");
    for (invalid, setting) in [
        (documents().min_size(0), "min_size()"),
        (documents().min_size(2), "min_size()"),
        (
            documents().max_size(8 * 1024).chunk_size(5 * 1024),
            "direct(true)",
        ),
    ] {
        let error = common::app([panel("admin", [invalid])])
            .boot()
            .await
            .expect_err("invalid limits");
        assert!(error.to_string().contains(setting));
    }
}

#[laravel::test]
async fn invalid_settings_stop_the_panel_at_startup() {
    let error = common::app([panel(
        "admin",
        [
            Upload::new("{bad}")
                .temporary_disk("public")
                .rate_limit(0)
                .metadata_rate_limit(0)
                .disk("missing")
                .directory("../outside")
                .max_size(0)
                .expires_after(Duration::ZERO),
            upload("documents").accepted_file_types(["image/*"]),
            upload("documents").directory("filament-uploads"),
        ],
    )])
    .boot()
    .await
    .expect_err("invalid setup")
    .to_string();
    for problem in [
        "simple upload name",
        "max_size()",
        "accepted_file_types()",
        "temporary_disk()",
        "rate_limit()",
        "metadata_rate_limit()",
        "disk() needs a configured",
        "directory()",
        "expires_after()",
    ] {
        assert!(error.contains(problem), "missing {problem}: {error}");
    }
}
