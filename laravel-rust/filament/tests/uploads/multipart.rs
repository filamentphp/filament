use std::sync::{Arc, Mutex};
use std::time::Duration;

use axum::Router;
use axum::http::{HeaderMap, Method, StatusCode, Uri};
use axum::response::{IntoResponse, Response};
use filament::forms::{FileUpload, Form};
use filament::{Page, Panel, Upload};
use laravel::config::filesystems::S3Disk;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::Value;
use tokio::net::TcpListener;

use super::{PNG, Selection, TARGET, common, metadata, panel, s3_app, upload};
use common::{METHODS, Submission};

const CHUNK: usize = 5 * 1024 * 1024;
const LAST: usize = 1024;
const SIZE: usize = CHUNK + LAST;

fn kilobytes(bytes: usize) -> u64 {
    (bytes / 1024) as u64
}

fn direct(name: &str) -> Upload {
    upload(name)
        .temporary_disk("s3")
        .direct(true)
        .max_size(kilobytes(SIZE))
        .chunk_size(kilobytes(CHUNK))
}

#[laravel::test]
async fn the_panel_requires_direct_s3_and_at_most_one_thousand_valid_parts() {
    const MAXIMUM: usize = 5 * 1024 * 1024 * 1024;
    let documents = direct("documents");
    for invalid in [
        documents.clone().direct(false),
        documents.clone().temporary_disk("local"),
        documents.clone().chunk_size(0),
        documents.clone().chunk_size(kilobytes(CHUNK) - 1),
        documents.clone().chunk_size(kilobytes(SIZE)),
        upload("documents")
            .temporary_disk("s3")
            .direct(true)
            .max_size(kilobytes(MAXIMUM) + 1),
        documents
            .clone()
            .chunk_size(kilobytes(MAXIMUM) + 1)
            .max_size(kilobytes(MAXIMUM) + 2),
        documents.clone().max_size(kilobytes(CHUNK) * 1000 + 1),
    ] {
        let app = s3_app([panel("admin", [invalid])]);
        let error = app
            .boot()
            .await
            .expect_err("invalid multipart configuration");
        assert!(error.to_string().contains("upload \"documents\""));
    }
    let panel = panel(
        "admin",
        [
            documents.max_size(kilobytes(CHUNK) * 1000),
            direct("images")
                .chunk_size(kilobytes(MAXIMUM))
                .max_size(kilobytes(MAXIMUM) + 1),
        ],
    );
    let app = s3_app([panel]);
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.chunkSize", kilobytes(CHUNK))
        .equals("page.schema.0.schema.0.props.direct", true);
    app.post(METHODS)
        .header("x-filament-upload", "sign")
        .header("x-owner", "member")
        .json(json!({"component":"settings.other1", "size": MAXIMUM + 1}))
        .await
        .assert_status(413);
}

fn request(app: &Application, operation: &str) -> TestRequest {
    app.post(METHODS)
        .header("x-filament-upload", operation)
        .header("x-owner", "member")
}

#[laravel::test]
async fn starting_and_signing_charge_signing_while_completion_and_abort_charge_intake() {
    let app = s3_app([panel("admin", [direct("documents").rate_limit(2)])]);
    for operation in ["start", "sign-part", "complete", "abort"] {
        request(&app, operation)
            .json(json!({"component": TARGET}))
            .await
            .assert_status(422);
    }
    for operation in ["sign", "finish"] {
        request(&app, operation)
            .json(json!({"component": TARGET}))
            .await
            .assert_status(429);
    }
}

fn part(number: u32, size: usize, tag: &str) -> String {
    format!("<Part><PartNumber>{number}</PartNumber><ETag>{tag}</ETag><Size>{size}</Size></Part>")
}

struct Bucket {
    parts: String,
    object: Vec<u8>,
    modified: String,
    no_such_upload: Option<Method>,
    read_failure: Option<StatusCode>,
    completed: Vec<String>,
    aborted: Vec<String>,
}

impl Bucket {
    // The disk fake can't serve the SDK's multipart requests. Exercise the real SDK against
    // a local HTTP endpoint, including its signed requests, XML and completed-object reads.
    async fn serve(documents: Upload) -> (Application, Arc<Mutex<Self>>) {
        let mut object = PNG.to_vec();
        object.resize(SIZE, 42);
        let now = Timestamp::from_second(Timestamp::now().as_second()).expect("time");
        let bucket = Arc::new(Mutex::new(Self {
            parts: part(1, CHUNK, "first-tag") + &part(2, LAST, "last-tag"),
            object,
            modified: now.strftime("%a, %d %b %Y %H:%M:%S GMT").to_string(),
            no_such_upload: None,
            read_failure: None,
            completed: Vec::new(),
            aborted: Vec::new(),
        }));
        let state = Arc::clone(&bucket);
        let router = Router::new().fallback(
            move |method: Method, uri: Uri, headers: HeaderMap, body: String| async move {
                assert!(
                    uri.path().starts_with("/private/staging/filament-uploads/"),
                    "{uri}"
                );
                if uri.query().is_some_and(|query| query.contains("uploads")) {
                    assert_eq!(headers["x-amz-server-side-encryption"], "aws:kms");
                    assert_eq!(
                        headers["x-amz-server-side-encryption-aws-kms-key-id"],
                        "alias/uploads"
                    );
                    assert_eq!(
                        headers["x-amz-server-side-encryption-bucket-key-enabled"],
                        "true"
                    );
                    assert_eq!(headers["x-amz-storage-class"], "STANDARD_IA");
                }
                state.lock().expect("bucket").respond(&method, &uri, body)
            },
        );
        let listener = TcpListener::bind("127.0.0.1:0").await.expect("listen");
        let endpoint = format!("http://{}", listener.local_addr().expect("address"));
        tokio::spawn(axum::serve(listener, router).into_future());

        let form = Form::new("settings")
            .schema((
                FileUpload::new("reference")
                    .key("attachment")
                    .upload(documents.clone())
                    .store_files(false),
                FileUpload::new("sibling")
                    .upload(documents)
                    .store_files(false),
                FileUpload::new("photos")
                    .upload(direct("photos"))
                    .store_files(false),
            ))
            .submit_using(|context, input: Selection| async move {
                let upload = context.upload(TARGET)?;
                assert_eq!(upload.temporary(&input.reference).await?.size, SIZE as u64);
                upload.store(&input.reference).await?;
                Ok(())
            });
        let app = common::configure([
            Panel::new("admin").pages([
                Page::new("settings").content([form.clone()]),
                Page::new("another").content([form]),
            ]),
            panel("staff", [direct("documents")]),
        ])
        .with_config(move |config, _| {
            config.filesystems.add_disk(
                "s3",
                S3Disk::new("private", "eu-west-2")
                    .endpoint(endpoint)
                    .path_style()
                    .prefix("staging")
                    .server_side_encryption("aws:kms")
                    .kms_key_id("alias/uploads")
                    .bucket_key_enabled()
                    .storage_class("STANDARD_IA")
                    .credentials("example", "example"),
            );
        })
        .create();
        app.travel_to(now);
        (app, bucket)
    }

    fn respond(&mut self, method: &Method, uri: &Uri, body: String) -> Response {
        let query = uri.query().unwrap_or_default();
        let transfer = query.contains("uploadId=test-id");
        if transfer && self.no_such_upload.as_ref() == Some(method) {
            return (
                StatusCode::NOT_FOUND,
                "<Error><Code>NoSuchUpload</Code></Error>",
            )
                .into_response();
        }
        match *method {
            Method::POST if query.contains("uploads") => "<InitiateMultipartUploadResult><UploadId>test-id</UploadId></InitiateMultipartUploadResult>".into_response(),
            Method::GET if transfer => format!("<ListPartsResult>{}</ListPartsResult>", self.parts).into_response(),
            Method::POST if transfer => {
                self.completed.push(body);
                "<CompleteMultipartUploadResult><ETag>result</ETag></CompleteMultipartUploadResult>".into_response()
            }
            Method::DELETE if transfer => {
                self.aborted.push(uri.path().to_owned());
                StatusCode::NO_CONTENT.into_response()
            }
            Method::GET => match self.read_failure {
                Some(StatusCode::NOT_FOUND) => (StatusCode::NOT_FOUND, "<Error><Code>NoSuchKey</Code></Error>").into_response(),
                Some(status) => status.into_response(),
                None => ([("last-modified", self.modified.clone())], self.object.clone()).into_response(),
            },
            _ => StatusCode::BAD_REQUEST.into_response(),
        }
    }
}

async fn start(app: &Application) -> Value {
    let response = request(app, "start")
        .json(json!({"component":TARGET,"size": SIZE}))
        .await;
    let body = response.assert_ok().json();
    assert!(
        body["ticket"]
            .as_str()
            .expect("ticket")
            .starts_with("stage:")
    );
    assert_eq!(body, json!({"ticket": body["ticket"]}));
    json!({"component": TARGET, "ticket": body["ticket"]})
}

#[laravel::test]
async fn multipart_tickets_authorize_only_the_declared_parts_in_the_original_scope_for_an_hour() {
    let (app, bucket) = Bucket::serve(direct("documents")).await;
    let single = request(&app, "sign")
        .json(json!({"component": TARGET, "size": 512}))
        .await;
    assert_eq!(
        single.assert_ok().json()["headers"],
        json!({
            "x-amz-server-side-encryption": "aws:kms",
            "x-amz-server-side-encryption-aws-kms-key-id": "alias/uploads",
            "x-amz-server-side-encryption-bucket-key-enabled": "true",
            "x-amz-storage-class": "STANDARD_IA",
        })
    );
    for (size, status) in [(CHUNK, 422), (SIZE + 1, 413)] {
        request(&app, "start")
            .json(json!({"component": TARGET, "size": size}))
            .await
            .assert_status(status);
    }
    let body = start(&app).await;
    let ticket = &body["ticket"];
    let sign = |number: Value| {
        request(&app, "sign-part")
            .json(json!({"component":TARGET,"ticket": ticket, "partNumber": number}))
    };
    for number in [json!(0), json!(3), json!(1.2), json!("1"), json!(null)] {
        sign(number).await.assert_status(422);
    }
    let signed = sign(json!(1)).await.assert_ok().json();
    let url = signed["url"].as_str().expect("URL");
    assert!(url.starts_with("http://127.0.0.1:"));
    for required in [
        "/private/staging/filament-uploads/documents/",
        "uploadId=test-id",
        "partNumber=1",
        "X-Amz-Credential=example",
        "eu-west-2",
        "X-Amz-Expires=300",
        "X-Amz-Signature=",
    ] {
        assert!(url.contains(required), "missing {required}");
    }
    assert_eq!(signed["headers"], json!({}));
    for operation in ["abort", "complete", "sign-part"] {
        let post = |url, component| {
            app.post(url)
                .header("x-filament-upload", operation)
                .json(json!({"component":component,"ticket":ticket,"partNumber":1}))
        };
        post(METHODS, TARGET).await.assert_status(403);
        for (url, component, owner) in [
            (METHODS, TARGET, "other"),
            (METHODS, "settings.photos", "member"),
            (METHODS, "settings.sibling", "member"),
            ("/admin/another", TARGET, "member"),
            ("/staff/settings", TARGET, "member"),
        ] {
            post(url, component)
                .header("x-owner", owner)
                .await
                .assert_not_found();
        }
    }
    request(&app, "finish").json(&body).await.assert_not_found();
    metadata(&app, ticket)
        .header("x-owner", "member")
        .await
        .assert_not_found();
    let single = request(&app, "sign")
        .json(json!({"component":TARGET,"size": 1024}))
        .await
        .assert_ok()
        .json();
    request(&app, "complete")
        .json(json!({"component":TARGET,"ticket":single["ticket"]}))
        .await
        .assert_not_found();
    app.travel(Duration::from_secs(3599));
    let last = sign(json!(2)).await.assert_ok().json();
    assert!(
        last["url"]
            .as_str()
            .expect("last URL")
            .contains("X-Amz-Expires=1&")
    );
    app.travel(Duration::from_secs(1));
    sign(json!(2)).await.assert_not_found();
    request(&app, "abort").json(&body).await.assert_not_found();
    request(&app, "abort")
        .json(start(&app).await)
        .await
        .assert_no_content();
    assert_eq!(bucket.lock().expect("bucket").aborted.len(), 1);
}

#[laravel::test]
async fn completion_uses_only_the_exact_ordered_parts_and_tags_reported_by_s3() {
    let (app, bucket) = Bucket::serve(direct("documents")).await;
    let body = start(&app).await;
    let first = part(1, CHUNK, "first-tag");
    let last = part(2, LAST, "last-tag");
    for parts in [
        first.clone(),
        last.clone() + &first,
        first.clone() + &part(1, LAST, "duplicate"),
        first.clone() + &part(2, LAST + 1, "wrong-size"),
        part(1, CHUNK - 1, "short") + &last,
        first.clone() + &part(2, LAST, ""),
        format!("{first}{last}<IsTruncated>true</IsTruncated>"),
        format!("{first}{last}{last}"),
    ] {
        bucket.lock().expect("bucket").parts = parts;
        request(&app, "complete")
            .json(&body)
            .await
            .assert_status(422);
    }
    assert_eq!(
        bucket.lock().expect("bucket").completed,
        Vec::<String>::new()
    );
    bucket.lock().expect("bucket").parts = first + &last;
    let file = request(&app, "complete")
        .json(&body)
        .await
        .assert_status(201)
        .json();
    assert_eq!(file["size"], SIZE);
    assert_eq!(file["mimeType"], "image/png");
    assert!(
        file["reference"]
            .as_str()
            .expect("reference")
            .starts_with("tmp:")
    );
    metadata(&app, &file["reference"])
        .header("x-owner", "member")
        .await
        .assert_ok();
    let bucket = bucket.lock().expect("bucket");
    assert_eq!(bucket.completed.len(), 1);
    assert!(bucket.completed[0].contains("first-tag"));
    assert!(bucket.completed[0].contains("last-tag"));
}

#[laravel::test]
async fn submitting_a_multipart_file_copies_the_entire_stream_and_rejects_a_truncated_source() {
    let (app, bucket) = Bucket::serve(direct("documents")).await;
    app.scope(async || {
        let local = storage::fake("local").expect("local");
        let file = request(&app, "complete")
            .json(start(&app).await)
            .await
            .assert_status(201)
            .json();
        let state = common::submit(json!({"reference": file["reference"]}));
        let submit = || {
            app.post(common::METHODS)
                .header("x-owner", "member")
                .json(&state)
        };
        submit().await.assert_submitted();
        let path = local
            .all_files("uploads")
            .try_next()
            .await
            .expect("files")
            .expect("copy");
        let expected = bucket.lock().expect("bucket").object.clone();
        local.assert_contents(&path, expected).await;
        bucket.lock().expect("bucket").object.truncate(SIZE - 1);
        submit().await.assert_errors(&["reference"]);
    })
    .await;
}

#[laravel::test]
async fn retrying_a_lost_completion_rechecks_the_saved_object_without_extending_its_lifetime() {
    let documents = direct("documents")
        .expires_after(Duration::from_secs(60))
        .accept_using(|_, bytes, _| async move { Ok(bytes.last() == Some(&42)) });
    let (app, bucket) = Bucket::serve(documents).await;
    let body = start(&app).await;
    let complete = || request(&app, "complete").json(&body);
    complete().await.assert_status(201);
    app.travel(Duration::from_secs(45));
    for method in [Method::GET, Method::POST] {
        bucket.lock().expect("bucket").no_such_upload = Some(method);
        complete().await.assert_status(201);
    }
    bucket.lock().expect("bucket").object[SIZE - 1] = 0;
    complete().await.assert_status(422).assert_dont_see("tmp:");
    bucket.lock().expect("bucket").object[SIZE - 1] = 42;
    let replay = complete().await.assert_status(201).json();
    app.travel(Duration::from_secs(15));
    metadata(&app, &replay["reference"])
        .header("x-owner", "member")
        .await
        .assert_not_found();
    complete().await.assert_not_found();
    assert_eq!(bucket.lock().expect("bucket").completed.len(), 1);
}

#[laravel::test]
async fn completion_distinguishes_missing_objects_from_storage_failures_after_an_abort() {
    let (app, bucket) = Bucket::serve(direct("documents")).await;
    let body = start(&app).await;
    request(&app, "abort").json(&body).await.assert_no_content();
    bucket.lock().expect("bucket").no_such_upload = Some(Method::GET);
    for (failure, expected) in [
        (StatusCode::NOT_FOUND, 404),
        (StatusCode::SERVICE_UNAVAILABLE, 500),
    ] {
        bucket.lock().expect("bucket").read_failure = Some(failure);
        request(&app, "complete")
            .json(&body)
            .await
            .assert_status(expected)
            .assert_dont_see("tmp:");
    }
}

#[laravel::test]
async fn the_finished_object_must_match_the_declared_size_signature_and_full_content_check() {
    let (app, bucket) = Bucket::serve(direct("documents")).await;
    for bytes in [vec![0; SIZE], PNG.to_vec(), {
        let mut oversized = PNG.to_vec();
        oversized.resize(SIZE + 1, 42);
        oversized
    }] {
        bucket.lock().expect("bucket").object = bytes;
        request(&app, "complete")
            .json(start(&app).await)
            .await
            .assert_status(422)
            .assert_dont_see("tmp:");
    }

    let documents = direct("documents").accept_using(|_, bytes, mime_type| async move {
        assert_eq!(mime_type, "image/png");
        assert_eq!(bytes.len(), SIZE);
        Ok(bytes[SIZE - 1] == 42)
    });
    let (app, bucket) = Bucket::serve(documents).await;
    request(&app, "complete")
        .json(start(&app).await)
        .await
        .assert_status(201);
    bucket.lock().expect("bucket").object[SIZE - 1] = 0;
    request(&app, "complete")
        .json(start(&app).await)
        .await
        .assert_status(422)
        .assert_dont_see("tmp:");
}
