use std::collections::BTreeMap;
use std::error::Error;
use std::time::Duration;

use laravel::OrAbort;
use laravel::config::filesystems::DiskConfig;
use laravel::http::{IntoResponse, Json, NoContent, Response};
use laravel::storage;
use laravel::storage::aws_sdk_s3::Client;
use laravel::storage::aws_sdk_s3::error::{ProvideErrorMetadata, SdkError};
use laravel::storage::aws_sdk_s3::presigning::PresigningConfig;
use laravel::storage::aws_sdk_s3::types::{CompletedMultipartUpload, CompletedPart, Part};
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{MAX_PARTS, STAGING_LIFETIME, Ticket, UploadRequest, drain, storage_failure};

const LIFETIME: Duration = Duration::from_secs(3600);

#[derive(Clone, Copy)]
pub(super) enum Operation {
    Start,
    SignPart,
    Complete,
    Abort,
}

impl Operation {
    pub(super) fn parse(action: &str) -> laravel::Result<Self> {
        match action {
            "start" => Ok(Self::Start),
            "sign-part" => Ok(Self::SignPart),
            "complete" => Ok(Self::Complete),
            "abort" => Ok(Self::Abort),
            _ => Err(laravel::abort(404)),
        }
    }

    pub(super) fn bucket(self) -> &'static str {
        match self {
            Self::Start | Self::SignPart => "sign",
            Self::Complete | Self::Abort => "intake",
        }
    }
}

#[derive(Deserialize, Serialize)]
struct Transfer {
    bucket: String,
    upload_id: String,
    chunk_bytes: u64,
}

impl UploadRequest<'_> {
    pub(super) async fn multipart(
        &self,
        operation: Operation,
        input: &Value,
    ) -> laravel::Result<Response> {
        let scope = self.scope().await?;
        let chunk_bytes = self.upload.chunk_bytes().or_abort(404)?;
        let config = laravel::config();
        let Some(DiskConfig::S3(disk)) = config.filesystems.disks.get(&self.upload.temporary_disk)
        else {
            return Err(laravel::abort(500));
        };
        let bucket = storage::disk(&self.upload.temporary_disk)?
            .s3_bucket()
            .await?;
        let client = &bucket.client;
        if matches!(operation, Operation::Start) {
            let size = self.checked_size(input["size"].as_u64().or_abort(422)?)?;
            if size <= chunk_bytes {
                return Err(laravel::abort(422));
            }
            let expires = laravel::now()
                .checked_add(LIFETIME)
                .map_err(|_| laravel::abort(500))?;
            let staging = self.issue(scope, size, expires.timestamp());
            let mut request = client
                .create_multipart_upload()
                .bucket(&bucket.bucket)
                .key(bucket.key(&self.temporary_path(&staging))?)
                .set_server_side_encryption(disk.server_side_encryption.as_deref().map(Into::into))
                .set_ssekms_key_id(disk.kms_key_id.clone())
                .set_bucket_key_enabled(disk.bucket_key_enabled.then_some(true))
                .set_storage_class(disk.storage_class.as_deref().map(Into::into));
            // S3 fixes the content type at initiation. Never take it from the browser.
            if let [mime_type] = self.upload.accepted_file_types.as_slice() {
                request = request.content_type(mime_type);
            }
            let created = request.send().await.map_err(s3_failure)?;
            let ticket = Ticket {
                staging,
                transfer: Transfer {
                    bucket: bucket.bucket,
                    upload_id: created
                        .upload_id
                        .filter(|id| !id.trim().is_empty())
                        .or_abort(500)?,
                    chunk_bytes,
                },
            };
            return Ok(Json(json!({"ticket": ticket.token()?})).into_response());
        }

        let ticket = self.verify_ticket::<Transfer>(&input["ticket"], &scope)?;
        if ticket.transfer.chunk_bytes != chunk_bytes || ticket.transfer.bucket != bucket.bucket {
            return Err(laravel::abort(404));
        }
        let path = self.temporary_path(&ticket.staging);
        let key = bucket.key(&path)?;
        match operation {
            Operation::Start => unreachable!(),
            Operation::SignPart => ticket.sign_part(client, &key, &input["partNumber"]).await,
            Operation::Complete => {
                // `NoSuchUpload` can mean S3 completed the upload but the response was lost.
                // Only this upload ID can write to the unique key, and completion consumes it.
                if let Err(error) = ticket.complete(client, &key).await
                    && error.status().as_u16() != 404
                {
                    return Err(error);
                }
                let mut temporary = ticket.staging;
                let (mime_type, object) = self
                    .checked_stream(&temporary.disk, &path, Some(temporary.size), 422)
                    .await?;
                drain(object.stream).await?;
                temporary.expires =
                    Timestamp::try_from(object.metadata.last_modified.or_abort(500)?)
                        .map_err(|_| laravel::abort(500))?
                        .checked_add(self.upload.expires_after)
                        .map_err(|_| laravel::abort(500))?
                        .as_second();
                self.verify(&temporary, &scope)?;
                let file = self.temporary_file(&temporary, mime_type)?;
                Ok(Json(self.links(file).await?).with_status(201))
            }
            Operation::Abort => {
                client
                    .abort_multipart_upload()
                    .bucket(&bucket.bucket)
                    .key(key)
                    .upload_id(ticket.transfer.upload_id)
                    .send()
                    .await
                    .map_err(s3_failure)?;
                Ok(NoContent.into_response())
            }
        }
    }
}

impl Ticket<Transfer> {
    fn part_size(&self, number: u16) -> laravel::Result<i64> {
        let chunk = self.transfer.chunk_bytes;
        let remaining = self.staging.size - u64::from(number - 1) * chunk;
        i64::try_from(chunk.min(remaining)).map_err(|_| laravel::abort(422))
    }

    async fn sign_part(
        &self,
        client: &Client,
        key: &str,
        number: &Value,
    ) -> laravel::Result<Response> {
        let number = number
            .as_u64()
            .filter(|number| {
                (1..=self.staging.size.div_ceil(self.transfer.chunk_bytes)).contains(number)
            })
            .and_then(|number| u16::try_from(number).ok())
            .or_abort(422)?;
        let remaining = self.staging.expires - laravel::now().timestamp().as_second();
        if remaining <= 0 {
            return Err(laravel::abort(404));
        }
        let lifetime = Duration::from_secs(remaining.unsigned_abs()).min(STAGING_LIFETIME);
        let signed = client
            .upload_part()
            .bucket(&self.transfer.bucket)
            .key(key)
            .upload_id(&self.transfer.upload_id)
            .part_number(i32::from(number))
            .content_length(self.part_size(number)?)
            .presigned(PresigningConfig::expires_in(lifetime)?)
            .await
            .map_err(s3_failure)?;
        let headers: BTreeMap<_, _> = signed
            .headers()
            .filter(|(name, _)| !matches!(*name, "host" | "content-length"))
            .collect();
        Ok(Json(json!({"url": signed.uri(), "headers": headers})).into_response())
    }

    async fn complete(&self, client: &Client, key: &str) -> laravel::Result<()> {
        let listed = client
            .list_parts()
            .bucket(&self.transfer.bucket)
            .key(key)
            .upload_id(&self.transfer.upload_id)
            .max_parts(i32::from(MAX_PARTS))
            .send()
            .await
            .map_err(s3_failure)?;
        if listed.is_truncated() == Some(true)
            || listed.parts().len() as u64 != self.staging.size.div_ceil(self.transfer.chunk_bytes)
        {
            return Err(laravel::abort(422));
        }
        let parts = (1..)
            .zip(listed.parts())
            .map(|(number, part)| self.checked_part(number, part))
            .collect::<laravel::Result<Vec<_>>>()?;
        client
            .complete_multipart_upload()
            .bucket(&self.transfer.bucket)
            .key(key)
            .upload_id(&self.transfer.upload_id)
            .multipart_upload(
                CompletedMultipartUpload::builder()
                    .set_parts(Some(parts))
                    .build(),
            )
            .send()
            .await
            .map_err(s3_failure)?;
        Ok(())
    }

    fn checked_part(&self, number: u16, part: &Part) -> laravel::Result<CompletedPart> {
        if part.part_number() != Some(i32::from(number))
            || part.size() != Some(self.part_size(number)?)
        {
            return Err(laravel::abort(422));
        }
        let tag = part
            .e_tag()
            .filter(|tag| !tag.trim().is_empty())
            .or_abort(422)?;
        Ok(CompletedPart::builder()
            .part_number(i32::from(number))
            .e_tag(tag)
            .build())
    }
}

fn s3_failure<E: Error + ProvideErrorMetadata + Send + Sync + 'static>(
    error: SdkError<E>,
) -> laravel::Error {
    match error
        .as_service_error()
        .and_then(ProvideErrorMetadata::code)
    {
        Some("NoSuchUpload") => laravel::abort(404),
        Some("InvalidPart" | "InvalidPartOrder" | "EntityTooSmall") => laravel::abort(422),
        _ => storage_failure(error.into()),
    }
}
