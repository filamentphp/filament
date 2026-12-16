use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::future;
use std::io::Cursor;
use std::slice;
use std::sync::Arc;

use image::{ImageFormat, ImageReader};
use laravel::validation::{self, InputValue, Rule, RuleError, ValidationRule};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{BoxFuture, CallbackFuture, Field, FieldBase, FieldName, ResolvedField};
use crate::props::{Prop, Props, non_empty};
use crate::upload::{self, FileName, Store, UploadMove, Url};
use crate::{Context, Upload, UploadFile};

type SaveFile = Arc<dyn Fn(Context, String) -> CallbackFuture<String> + Send + Sync>;

const IMAGE_TYPES: [&str; 3] = ["image/jpeg", "image/png", "image/webp"];
const DIMENSIONS_MESSAGE: &str = "The :attribute field has invalid image dimensions.";
/// The hidden context value holding the state path of the object whose fields' rules run.
pub(crate) const RULES_CONTAINER_KEY: &str = "filament.validation.container";

/// Builds [`Settings`] from a file upload, reading each setting with the macro `$read`.
macro_rules! settings {
    ($upload:expr, $read:ident) => {
        Settings {
            multiple: $read!($upload.multiple),
            min_files: $read!($upload.min_files),
            max_files: $read!($upload.max_files),
            max_parallel_uploads: $read!($upload.max_parallel_uploads),
            fetch_file_information: $read!($upload.fetch_file_information),
            mime_type_map: $read!($upload.mime_type_map),
            panel_layout: $read!($upload.panel_layout),
            avatar: $upload.avatar,
            image: ImageSettings {
                editor: $read!($upload.image_editor),
                circle_cropper: $read!($upload.circle_cropper),
                editable_svgs: $read!($upload.editable_svgs),
                orient_from_exif: $read!($upload.orient_images_from_exif),
                aspect_ratios: $read!($upload.image_aspect_ratio),
                crop: $read!($upload.automatically_crop_images_to_aspect_ratio),
                open_editor: $read!($upload.automatically_open_image_editor_for_aspect_ratio),
                editor_aspect_ratios: $read!($upload.image_editor_aspect_ratio_options),
                free_aspect_ratio: $read!($upload.image_editor_free_aspect_ratio),
                resize_mode: $read!($upload.automatically_resize_images_mode),
                resize_width: $read!($upload.automatically_resize_images_to_width),
                resize_height: $read!($upload.automatically_resize_images_to_height),
                upscale: $read!($upload.automatically_upscale_images_when_resizing),
                viewport_width: $read!($upload.image_editor_viewport_width),
                viewport_height: $read!($upload.image_editor_viewport_height),
                fill_color: $read!($upload.image_editor_empty_fill_color),
            },
        }
    };
}

/// How a [`FileUpload`] arranges its files, in rows without one.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FileUploadPanelLayout {
    /// A grid of files.
    Grid,
}

impl From<FileUploadPanelLayout> for Prop<FileUploadPanelLayout> {
    fn from(layout: FileUploadPanelLayout) -> Self {
        Self::fixed(layout)
    }
}

/// How the browser fits an image to its target dimensions.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FileUploadResizeMode {
    /// Fit within the dimensions while preserving the aspect ratio.
    Contain,
    /// Fill the dimensions by cropping.
    #[default]
    Cover,
    /// Stretch to the dimensions.
    Force,
}

impl From<FileUploadResizeMode> for Prop<FileUploadResizeMode> {
    fn from(mode: FileUploadResizeMode) -> Self {
        Self::fixed(mode)
    }
}

/// Laravel's `dimensions` rule for the images of a [`FileUpload`], which checks each file's
/// stored pixel dimensions on submission. Pass it to the field's `rules()`. It passes on other
/// fields.
///
/// ```no_run
/// use filament::forms::{Dimensions, FileUpload};
///
/// let banner = FileUpload::new("banner")
///     .image()
///     .rules([Dimensions::new().min_width(800).max_height(1080)]);
/// ```
#[derive(Clone, Copy, Debug, Default)]
pub struct Dimensions {
    min_width: Option<u32>,
    max_width: Option<u32>,
    min_height: Option<u32>,
    max_height: Option<u32>,
}

impl Dimensions {
    /// Allows images of any dimensions.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Requires at least this many pixels of width.
    #[must_use]
    pub fn min_width(mut self, pixels: u32) -> Self {
        self.min_width = Some(pixels);
        self
    }

    /// Allows at most this many pixels of width.
    #[must_use]
    pub fn max_width(mut self, pixels: u32) -> Self {
        self.max_width = Some(pixels);
        self
    }

    /// Requires at least this many pixels of height.
    #[must_use]
    pub fn min_height(mut self, pixels: u32) -> Self {
        self.min_height = Some(pixels);
        self
    }

    /// Allows at most this many pixels of height.
    #[must_use]
    pub fn max_height(mut self, pixels: u32) -> Self {
        self.max_height = Some(pixels);
        self
    }

    fn check(&self, field: &validation::Field<'_>) -> Result<(), RuleError> {
        for (dimension, minimum, maximum) in [
            ("width", self.min_width, self.max_width),
            ("height", self.min_height, self.max_height),
        ] {
            if minimum.unwrap_or(0) > maximum.unwrap_or(u32::MAX) {
                return Err(RuleError::Failed(laravel::Error::msg(format!(
                    "Dimensions min_{dimension}() must not exceed max_{dimension}()"
                ))));
            }
        }
        // The file upload records each file it checked before the field's rules run.
        if laravel::context::Context::current().is_none() {
            return Ok(());
        }
        // Rules run against the object holding the field, so `name` is relative to it.
        let container: String =
            laravel::context::get_hidden(RULES_CONTAINER_KEY).unwrap_or_default();
        let path = if container.is_empty() {
            field.name.to_owned()
        } else {
            format!("{container}.{}", field.name)
        };
        let mut references = Vec::new();
        submitted_references(field.value, &mut references);
        for reference in references {
            let Some(checked) =
                laravel::context::get_hidden::<CheckedImage>(&checked_image_key(&path, reference))
            else {
                continue;
            };
            if !checked
                .dimensions
                .is_some_and(|(width, height)| self.allows(width, height))
            {
                return Err(RuleError::invalid(checked.message));
            }
        }
        Ok(())
    }

    fn allows(&self, width: u32, height: u32) -> bool {
        (self.min_width.unwrap_or(0)..=self.max_width.unwrap_or(u32::MAX)).contains(&width)
            && (self.min_height.unwrap_or(0)..=self.max_height.unwrap_or(u32::MAX))
                .contains(&height)
    }
}

impl ValidationRule for Dimensions {
    fn validate(
        &self,
        field: &validation::Field<'_>,
    ) -> impl Future<Output = Result<(), RuleError>> + Send {
        future::ready(self.check(field))
    }
}

impl From<Dimensions> for Rule {
    fn from(dimensions: Dimensions) -> Self {
        Rule::custom(dimensions)
    }
}

#[derive(Deserialize, Serialize)]
struct CheckedImage {
    dimensions: Option<(u32, u32)>,
    message: String,
}

fn checked_image_key(path: &str, reference: &str) -> String {
    // A JSON pair keeps a path ending in a dot apart from a reference starting with one.
    format!("filament.uploads.dimensions.{}", json!([path, reference]))
}

fn submitted_references<'a>(value: Option<&'a InputValue>, references: &mut Vec<&'a str>) {
    match value {
        Some(InputValue::String(reference)) => references.push(reference),
        Some(InputValue::Array(files)) => {
            for file in files {
                submitted_references(Some(file), references);
            }
        }
        Some(InputValue::Object(file)) => submitted_references(file.get("reference"), references),
        _ => {}
    }
}

/// A field holding a reference to an authorized temporary or existing file, or an ordered list
/// of references with [`Self::multiple`]. Stores new files on submission by default.
#[derive(Clone, Debug)]
pub struct FileUpload {
    field: FieldBase,
    upload: Upload,
    overrides: PolicyOverrides,
    policy: Upload,
    storage: Storage,
    mime_type_map: Prop<BTreeMap<String, String>>,
    multiple: Prop<bool>,
    min_files: Prop<usize>,
    max_files: Prop<Option<usize>>,
    max_parallel_uploads: Prop<usize>,
    with_file_names: bool,
    fetch_file_information: Prop<bool>,
    reorderable: Prop<bool>,
    deletable: Prop<bool>,
    pasteable: Prop<bool>,
    previewable: Prop<bool>,
    openable: Prop<bool>,
    downloadable: Prop<bool>,
    panel_layout: Prop<Option<FileUploadPanelLayout>>,
    avatar: bool,
    placeholder: Prop<String>,
    uploading_message: Prop<String>,
    upload_failed_message: Prop<String>,
    image_editor: Prop<bool>,
    circle_cropper: Prop<bool>,
    editable_svgs: Prop<bool>,
    orient_images_from_exif: Prop<bool>,
    image_aspect_ratio: Prop<Vec<String>>,
    automatically_crop_images_to_aspect_ratio: Prop<bool>,
    automatically_open_image_editor_for_aspect_ratio: Prop<bool>,
    image_editor_aspect_ratio_options: Prop<Vec<String>>,
    image_editor_free_aspect_ratio: Prop<bool>,
    automatically_resize_images_mode: Prop<FileUploadResizeMode>,
    automatically_resize_images_to_width: Prop<Option<u32>>,
    automatically_resize_images_to_height: Prop<Option<u32>>,
    automatically_upscale_images_when_resizing: Prop<bool>,
    image_editor_viewport_width: Prop<u32>,
    image_editor_viewport_height: Prop<u32>,
    image_editor_empty_fill_color: Prop<Option<String>>,
}

field_builders!(FileUpload);

impl FileUpload {
    /// Creates a field for `name` with the default `file-upload` policy, which authorizes
    /// signed-in users. Replace it with [`Self::upload`].
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        let upload = Upload::new("file-upload");
        Self {
            field: FieldBase::new("file-upload", name),
            policy: upload.clone(),
            upload,
            overrides: PolicyOverrides::default(),
            storage: Storage {
                store_files: true.into(),
                move_files: false.into(),
                save: None,
            },
            mime_type_map: Prop::fixed(BTreeMap::new()),
            multiple: false.into(),
            min_files: 0.into(),
            max_files: Prop::fixed(None),
            max_parallel_uploads: 2.into(),
            with_file_names: false,
            fetch_file_information: true.into(),
            reorderable: false.into(),
            deletable: true.into(),
            pasteable: true.into(),
            previewable: true.into(),
            openable: false.into(),
            downloadable: false.into(),
            panel_layout: Prop::fixed(None),
            avatar: false,
            placeholder: "".into(),
            uploading_message: "".into(),
            upload_failed_message: "".into(),
            image_editor: false.into(),
            circle_cropper: false.into(),
            editable_svgs: false.into(),
            orient_images_from_exif: true.into(),
            image_aspect_ratio: Prop::fixed(Vec::new()),
            automatically_crop_images_to_aspect_ratio: false.into(),
            automatically_open_image_editor_for_aspect_ratio: false.into(),
            image_editor_aspect_ratio_options: Prop::fixed(Vec::new()),
            image_editor_free_aspect_ratio: false.into(),
            automatically_resize_images_mode: FileUploadResizeMode::Cover.into(),
            automatically_resize_images_to_width: Prop::fixed(None),
            automatically_resize_images_to_height: Prop::fixed(None),
            automatically_upscale_images_when_resizing: true.into(),
            image_editor_viewport_width: 600.into(),
            image_editor_viewport_height: 400.into(),
            image_editor_empty_fill_color: Prop::fixed(None),
        }
        .with_storage()
    }

    /// Replaces the policy for this field's uploads and existing files. The field's own
    /// storage, type, size, naming and link settings replace the policy's.
    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = policy;
        self.with_policy()
    }

    /// Sets the disk for this field's permanent files, instead of the policy's. Use a fixed name
    /// or a closure, not an expression.
    #[must_use]
    pub fn disk(mut self, disk: impl Into<Prop<String>>) -> Self {
        self.overrides.disk = Some(disk.into());
        self.with_policy()
    }

    /// Sets the directory for this field's new permanent files, instead of the policy's. Use a
    /// fixed path or a closure, not an expression.
    #[must_use]
    pub fn directory(mut self, directory: impl Into<Prop<String>>) -> Self {
        self.overrides.directory = Some(directory.into());
        self.with_policy()
    }

    /// Replaces the exact MIME types this field accepts, instead of the policy's.
    ///
    /// # Panics
    ///
    /// Panics for an empty list.
    #[must_use]
    pub fn accepted_file_types(
        mut self,
        types: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        let types: Vec<String> = types.into_iter().map(Into::into).collect();
        assert!(
            !types.is_empty(),
            "accepted_file_types() needs at least one MIME type"
        );
        self.overrides.accepted_file_types = Some(types);
        self.with_policy()
    }

    /// Accepts JPEG, PNG and WebP images, replacing the accepted file types.
    #[must_use]
    pub fn image(self) -> Self {
        self.accepted_file_types(IMAGE_TYPES)
    }

    /// Sets this field's size limit in kilobytes, instead of the policy's.
    #[must_use]
    pub fn max_size(mut self, kilobytes: u64) -> Self {
        self.overrides.max_size = Some(kilobytes);
        self.with_policy()
    }

    /// Sets this field's minimum size in kilobytes, instead of the policy's.
    #[must_use]
    pub fn min_size(mut self, kilobytes: u64) -> Self {
        self.overrides.min_size = Some(Some(kilobytes));
        self.with_policy()
    }

    /// Accepts any nonempty file in this field, without the policy's minimum size.
    #[must_use]
    pub fn without_min_size(mut self) -> Self {
        self.overrides.min_size = Some(None);
        self.with_policy()
    }

    /// Replaces the random name of this field's new permanent copies, instead of the policy's,
    /// as [`Upload::get_uploaded_file_name_for_storage_using`] does.
    #[must_use]
    pub fn get_uploaded_file_name_for_storage_using<F, Fut>(mut self, name: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.overrides.file_name = Some(upload::file_name(name));
        self.with_policy()
    }

    /// Supplies the link for opening this field's files, instead of the policy's.
    #[must_use]
    pub fn get_openable_file_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.overrides.open_url = Some(upload::link(url));
        self.with_policy()
    }

    /// Supplies the download link for this field's files, instead of the policy's.
    #[must_use]
    pub fn get_downloadable_file_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.overrides.download_url = Some(upload::link(url));
        self.with_policy()
    }

    /// Submits disk-relative paths, copying new files only after form validation, before
    /// `submit_using()`. On by default. `false` submits temporary references for you to handle.
    #[must_use]
    pub fn store_files(mut self, store: impl Into<Prop<bool>>) -> Self {
        self.storage.store_files = store.into();
        self.with_storage()
    }

    /// Deletes each temporary file after the form saves. A failed save discards the new
    /// copy instead so the same upload can be submitted again. Off by default.
    #[must_use]
    pub fn move_files(mut self, move_files: impl Into<Prop<bool>>) -> Self {
        self.storage.move_files = move_files.into();
        self.with_storage()
    }

    /// While storing files, converts each validated temporary reference to a durable ID
    /// instead, leaving authorized existing IDs untouched.
    #[must_use]
    pub fn save_uploaded_file_using<F, Fut>(mut self, save: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.storage.save = Some(Arc::new(move |context, reference| {
            Box::pin(save(context, reference))
        }));
        self.with_storage()
    }

    /// Replaces the browser's extension hints. Map lowercase ASCII letters and digits without
    /// a leading dot to MIME types already accepted by the upload.
    ///
    /// # Panics
    ///
    /// Panics for an empty map.
    #[must_use]
    pub fn mime_type_map(mut self, map: impl Into<Prop<BTreeMap<String, String>>>) -> Self {
        self.mime_type_map = map.into();
        assert!(
            self.mime_type_map.value().is_none_or(|map| !map.is_empty()),
            "mime_type_map() needs at least one extension"
        );
        self
    }

    /// Submits an ordered list of distinct files instead of one file or `null`.
    #[must_use]
    pub fn multiple(mut self, multiple: impl Into<Prop<bool>>) -> Self {
        self.multiple = multiple.into();
        self
    }

    /// Sets the fewest files required on submission, zero by default.
    #[must_use]
    pub fn min_files(mut self, minimum: impl Into<Prop<usize>>) -> Self {
        self.min_files = minimum.into();
        self
    }

    /// Sets the most files allowed, one by default, or 30 for a multiple upload.
    #[must_use]
    pub fn max_files(mut self, maximum: impl Into<Prop<usize>>) -> Self {
        self.max_files = maximum.into().optional();
        self
    }

    /// Sets the number of concurrent transfers in the browser, two by default.
    #[must_use]
    pub fn max_parallel_uploads(mut self, maximum: impl Into<Prop<usize>>) -> Self {
        self.max_parallel_uploads = maximum.into();
        self
    }

    /// Submits each file as `{reference, name}`. Never use the client name as a storage path.
    #[must_use]
    pub fn with_file_names(mut self, enabled: bool) -> Self {
        self.with_file_names = enabled;
        self
    }

    /// Fetches metadata for existing references in the browser by default. Disabling this
    /// doesn't skip the server's checks on submission.
    #[must_use]
    pub fn fetch_file_information(mut self, fetch: impl Into<Prop<bool>>) -> Self {
        self.fetch_file_information = fetch.into();
        self
    }

    /// Shows reordering controls. The server accepts any order either way.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = reorderable.into();
        self
    }

    /// Shows deletion controls by default. Deleting a file doesn't remove it from storage.
    #[must_use]
    pub fn deletable(mut self, deletable: impl Into<Prop<bool>>) -> Self {
        self.deletable = deletable.into();
        self
    }

    /// Allows pasting files by default.
    #[must_use]
    pub fn pasteable(mut self, pasteable: impl Into<Prop<bool>>) -> Self {
        self.pasteable = pasteable.into();
        self
    }

    /// Shows available previews by default.
    #[must_use]
    pub fn previewable(mut self, previewable: impl Into<Prop<bool>>) -> Self {
        self.previewable = previewable.into();
        self
    }

    /// Offers to open files at their [`Self::get_openable_file_url_using`] links or preview
    /// links.
    #[must_use]
    pub fn openable(mut self, openable: impl Into<Prop<bool>>) -> Self {
        self.openable = openable.into();
        self
    }

    /// Offers to download files at their [`Self::get_downloadable_file_url_using`] links.
    #[must_use]
    pub fn downloadable(mut self, downloadable: impl Into<Prop<bool>>) -> Self {
        self.downloadable = downloadable.into();
        self
    }

    /// Arranges the files, in rows by default.
    #[must_use]
    pub fn panel_layout(mut self, layout: impl Into<Prop<FileUploadPanelLayout>>) -> Self {
        self.panel_layout = layout.into().optional();
        self
    }

    /// Shows one image as a compact circle, cropped square and covering 500 by 500 pixels
    /// without upscaling. Later image settings replace these.
    #[must_use]
    pub fn avatar(self) -> Self {
        let mut avatar = self
            .multiple(false)
            .max_files(1)
            .image()
            .image_aspect_ratio("1:1")
            .automatically_crop_images_to_aspect_ratio(true)
            .automatically_resize_images_mode(FileUploadResizeMode::Cover)
            .automatically_resize_images_to_width(500)
            .automatically_resize_images_to_height(500)
            .automatically_upscale_images_when_resizing(false);
        avatar.avatar = true;
        avatar
    }

    /// Sets the text inviting the user to add files. Without one, or when it's empty, the field
    /// shows "Choose file", or "Choose files" with [`Self::multiple`].
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Sets the status message during a transfer, "Uploading file..." without one or when it's
    /// empty.
    #[must_use]
    pub fn uploading_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.uploading_message = message.into();
        self
    }

    /// Sets the status message when a transfer fails, "Upload failed." without one or when it's
    /// empty.
    #[must_use]
    pub fn upload_failed_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.upload_failed_message = message.into();
        self
    }

    /// Enables the browser's image editor. Accept only JPEG, PNG and WebP files.
    #[must_use]
    pub fn image_editor(mut self, editor: impl Into<Prop<bool>>) -> Self {
        self.image_editor = editor.into();
        self
    }

    /// Masks the editor's crop as a circle, cropping 1:1.
    #[must_use]
    pub fn circle_cropper(mut self, circle: impl Into<Prop<bool>>) -> Self {
        self.circle_cropper = circle.into();
        self
    }

    /// Lets the editor convert a local SVG to PNG before uploading, never uploading the SVG.
    /// Requires `image_editor(true)` and accepting `image/png`.
    #[must_use]
    pub fn editable_svgs(mut self, editable: impl Into<Prop<bool>>) -> Self {
        self.editable_svgs = editable.into();
        self
    }

    /// Applies EXIF orientation before the browser crops or resizes, on by default. Doesn't
    /// affect the server's checks of the stored pixels.
    #[must_use]
    pub fn orient_images_from_exif(mut self, orient: impl Into<Prop<bool>>) -> Self {
        self.orient_images_from_exif = orient.into();
        self
    }

    /// Requires every file to be an image with one of these `"W:H"` ratios, such as `"16:9"`
    /// or `["16:9", "4:3"]`, checked on submission within half a pixel.
    ///
    /// # Panics
    ///
    /// Panics for an empty list or ratio.
    #[must_use]
    pub fn image_aspect_ratio(mut self, ratios: impl Into<Prop<Vec<String>>>) -> Self {
        self.image_aspect_ratio = ratios.into();
        assert!(
            self.image_aspect_ratio
                .value()
                .is_none_or(|ratios| has_ratios(ratios)),
            "image_aspect_ratio() needs at least one ratio, and no empty ones"
        );
        self
    }

    /// Crops new images to the one [`Self::image_aspect_ratio`] in the browser.
    #[must_use]
    pub fn automatically_crop_images_to_aspect_ratio(
        mut self,
        crop: impl Into<Prop<bool>>,
    ) -> Self {
        self.automatically_crop_images_to_aspect_ratio = crop.into();
        self
    }

    /// Opens the editor to crop a new image that doesn't match the one
    /// [`Self::image_aspect_ratio`].
    #[must_use]
    pub fn automatically_open_image_editor_for_aspect_ratio(
        mut self,
        open: impl Into<Prop<bool>>,
    ) -> Self {
        self.automatically_open_image_editor_for_aspect_ratio = open.into();
        self
    }

    /// Replaces the `"W:H"` ratios the editor offers, such as `["16:9", "4:3"]`.
    ///
    /// # Panics
    ///
    /// Panics for an empty list or ratio.
    #[must_use]
    pub fn image_editor_aspect_ratio_options(
        mut self,
        ratios: impl Into<Prop<Vec<String>>>,
    ) -> Self {
        self.image_editor_aspect_ratio_options = ratios.into();
        assert!(
            self.image_editor_aspect_ratio_options
                .value()
                .is_none_or(|ratios| has_ratios(ratios)),
            "image_editor_aspect_ratio_options() needs at least one ratio, and no empty ones"
        );
        self
    }

    /// Offers a free crop in the editor, before its [aspect ratio
    /// options](Self::image_editor_aspect_ratio_options).
    #[must_use]
    pub fn image_editor_free_aspect_ratio(mut self, free: impl Into<Prop<bool>>) -> Self {
        self.image_editor_free_aspect_ratio = free.into();
        self
    }

    /// Chooses how the browser resizes images, [`FileUploadResizeMode::Cover`] by default.
    #[must_use]
    pub fn automatically_resize_images_mode(
        mut self,
        mode: impl Into<Prop<FileUploadResizeMode>>,
    ) -> Self {
        self.automatically_resize_images_mode = mode.into();
        self
    }

    /// Sets the browser's target width in pixels. Without one, the width isn't resized.
    #[must_use]
    pub fn automatically_resize_images_to_width(mut self, width: impl Into<Prop<u32>>) -> Self {
        self.automatically_resize_images_to_width = width.into().optional();
        self
    }

    /// Sets the browser's target height in pixels. Without one, the height isn't resized.
    #[must_use]
    pub fn automatically_resize_images_to_height(mut self, height: impl Into<Prop<u32>>) -> Self {
        self.automatically_resize_images_to_height = height.into().optional();
        self
    }

    /// Allows resizing to enlarge a smaller image, on by default.
    #[must_use]
    pub fn automatically_upscale_images_when_resizing(
        mut self,
        upscale: impl Into<Prop<bool>>,
    ) -> Self {
        self.automatically_upscale_images_when_resizing = upscale.into();
        self
    }

    /// Sets the editor viewport width in pixels, 600 by default.
    #[must_use]
    pub fn image_editor_viewport_width(mut self, width: impl Into<Prop<u32>>) -> Self {
        self.image_editor_viewport_width = width.into();
        self
    }

    /// Sets the editor viewport height in pixels, 400 by default.
    #[must_use]
    pub fn image_editor_viewport_height(mut self, height: impl Into<Prop<u32>>) -> Self {
        self.image_editor_viewport_height = height.into();
        self
    }

    /// Sets the color filling the editor's empty space, transparent by default.
    ///
    /// # Panics
    ///
    /// Panics for empty text.
    #[must_use]
    pub fn image_editor_empty_fill_color(mut self, color: impl Into<Prop<String>>) -> Self {
        let color = color.into();
        assert!(
            color.value().is_none_or(|color| !color.is_empty()),
            "image_editor_empty_fill_color() needs a color"
        );
        self.image_editor_empty_fill_color = color.optional();
        self
    }

    fn with_policy(mut self) -> Self {
        let overrides = &self.overrides;
        let mut policy = self.upload.clone();
        if let Some(disk) = &overrides.disk {
            policy.disk = disk.clone();
        }
        if let Some(directory) = &overrides.directory {
            policy.directory = directory.clone();
        }
        if let Some(types) = &overrides.accepted_file_types {
            policy.accepted_file_types.clone_from(types);
        }
        if let Some(maximum) = overrides.max_size {
            policy.max_size = maximum;
        }
        if let Some(minimum) = overrides.min_size {
            policy.min_size = minimum;
        }
        if let Some(name) = &overrides.file_name {
            policy.file_name = Some(Arc::clone(name));
        }
        if let Some(url) = &overrides.open_url {
            policy.open_url = Some(Arc::clone(url));
        }
        if let Some(url) = &overrides.download_url {
            policy.download_url = Some(Arc::clone(url));
        }
        self.policy = policy;
        self
    }

    fn with_storage(mut self) -> Self {
        self.field.store_uploads = Some(Arc::new(self.storage.clone()));
        self.field.saves_file_ids = self.storage.save.is_some();
        self
    }

    /// The settings for `context`, failing when a closure's result is invalid.
    async fn settings(&self, context: &Context) -> laravel::Result<Settings> {
        macro_rules! resolved {
            ($setting:expr) => {
                $setting.resolve(context).await?
            };
        }
        let settings = settings!(self, resolved);
        if let Some(problem) = settings.problems(&self.policy, None).into_iter().next() {
            return Err(laravel::Error::msg(problem));
        }
        Ok(settings)
    }

    fn has_expression(&self) -> bool {
        self.mime_type_map.is_expression()
            || self.multiple.is_expression()
            || self.min_files.is_expression()
            || self.max_files.is_expression()
            || self.max_parallel_uploads.is_expression()
            || self.fetch_file_information.is_expression()
            || self.storage.store_files.is_expression()
            || self.storage.move_files.is_expression()
            || self.panel_layout.is_expression()
            || self.image_editor.is_expression()
            || self.circle_cropper.is_expression()
            || self.editable_svgs.is_expression()
            || self.orient_images_from_exif.is_expression()
            || self.image_aspect_ratio.is_expression()
            || self
                .automatically_crop_images_to_aspect_ratio
                .is_expression()
            || self
                .automatically_open_image_editor_for_aspect_ratio
                .is_expression()
            || self.image_editor_aspect_ratio_options.is_expression()
            || self.image_editor_free_aspect_ratio.is_expression()
            || self.automatically_resize_images_mode.is_expression()
            || self.automatically_resize_images_to_width.is_expression()
            || self.automatically_resize_images_to_height.is_expression()
            || self
                .automatically_upscale_images_when_resizing
                .is_expression()
            || self.image_editor_viewport_width.is_expression()
            || self.image_editor_viewport_height.is_expression()
            || self.image_editor_empty_fill_color.is_expression()
    }

    fn reference<'a>(&self, file: &'a Value) -> Option<&'a str> {
        let reference = if self.with_file_names {
            let object = file.as_object()?;
            let name = object.get("name")?.as_str()?;
            if object.len() != 2
                || name.trim().is_empty()
                || name.len() > 255
                || name.contains(['/', '\\'])
                || name.bytes().any(|byte| byte.is_ascii_control())
            {
                return None;
            }
            object.get("reference")?.as_str()?
        } else {
            file.as_str()?
        };
        (!reference.trim().is_empty()).then_some(reference)
    }
}

impl Field for FileUpload {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        if self.has_expression() {
            return Err(vec!["file upload count, storage, layout and image settings take fixed values or closures, not expressions".to_owned()]);
        }
        macro_rules! fixed {
            ($setting:expr) => {
                $setting.value().cloned().unwrap_or_default()
            };
        }
        let problems = settings!(self, fixed).problems(&self.policy, Some(self));
        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }

    fn upload_policy(&self) -> Option<&Upload> {
        Some(&self.policy)
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let settings = self.settings(context).await?;
            let definition = context.current_upload()?.definition();
            let or = |default: &'static str| {
                move |text: String| non_empty(text).unwrap_or_else(|| default.to_owned())
            };
            let placeholder = if settings.multiple {
                "Choose files"
            } else {
                "Choose file"
            };
            Props::new()
                .insert("direct", definition.is_direct())
                .insert("acceptedFileTypes", definition.file_types())
                .insert("mimeTypeMap", &settings.mime_type_map)
                .insert("minSize", definition.size_minimum())
                .insert("maxSize", definition.size_limit())
                .insert("chunkSize", definition.chunk_size_kilobytes())
                .insert("multiple", settings.multiple)
                .insert("minFiles", settings.min_files)
                .insert("maxFiles", settings.maximum())
                .insert("maxParallelUploads", settings.max_parallel_uploads)
                .insert("withFileNames", self.with_file_names)
                .insert("fetchFileInformation", settings.fetch_file_information)
                .insert("panelLayout", settings.panel_layout)
                .insert("avatar", self.avatar)
                .insert("image", settings.image.browser())
                .prop("reorderable", &self.reorderable, context)
                .await?
                .prop("deletable", &self.deletable, context)
                .await?
                .prop("pasteable", &self.pasteable, context)
                .await?
                .prop("previewable", &self.previewable, context)
                .await?
                .prop("openable", &self.openable, context)
                .await?
                .prop("downloadable", &self.downloadable, context)
                .await?
                .prop_map("placeholder", &self.placeholder, context, or(placeholder))
                .await?
                .prop_map(
                    "uploadingMessage",
                    &self.uploading_message,
                    context,
                    or("Uploading file..."),
                )
                .await?
                .prop_map(
                    "uploadFailedMessage",
                    &self.upload_failed_message,
                    context,
                    or("Upload failed."),
                )
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        self.browser_state(context, Value::Null)
    }

    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(
                if value.is_null() && self.multiple.resolve(context).await? {
                    Value::Array(Vec::new())
                } else {
                    value
                },
            )
        })
    }

    fn validates_protected_state(&self) -> bool {
        true
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let settings = self.settings(context).await?;
            let upload = context.current_upload()?;
            let invalid = || {
                Ok(Some(field.validation_message(
                    "file",
                    "The selected :attribute is invalid.",
                )))
            };
            let files = match value {
                Value::Array(files) if settings.multiple => files.as_slice(),
                _ if settings.multiple => return invalid(),
                Value::Null => &[],
                file => slice::from_ref(file),
            };
            if files.is_empty() && field.is_required() {
                return Ok(field.required_error(value));
            }
            if files.len() < settings.min_files {
                return Ok(Some(
                    field
                        .validation_message(
                            "min",
                            "The :attribute field must have at least :min files.",
                        )
                        .replace(":min", &settings.min_files.to_string()),
                ));
            }
            if files.len() > settings.maximum() {
                return Ok(Some(
                    field
                        .validation_message(
                            "max",
                            "The :attribute field must not have more than :max files.",
                        )
                        .replace(":max", &settings.maximum().to_string()),
                ));
            }

            // Reject the entire shape before doing any disk reads or application lookups.
            let mut seen = HashSet::new();
            let mut references = Vec::with_capacity(files.len());
            for file in files {
                let Some(reference) = self.reference(file) else {
                    return invalid();
                };
                if !seen.insert(reference) {
                    return invalid();
                }
                references.push(reference);
            }

            let ratios: Vec<f64> = settings
                .image
                .aspect_ratios
                .iter()
                .filter_map(|ratio| parse_ratio(ratio))
                .collect();
            // `Dimensions` rules read the checked images after this validation. A rule is opaque,
            // so any rules count, but only images are ever buffered.
            let checks = !ratios.is_empty() || self.field.has_rules();
            for reference in references {
                // The server filled this value itself, so it needs no check, as Classic
                // doesn't check saved files.
                if upload.is_filled(reference).await? {
                    continue;
                }
                let checked = if checks {
                    upload
                        .read_if(reference, |mime_type| IMAGE_TYPES.contains(&mime_type))
                        .await
                        .map(|(file, bytes)| {
                            Some(bytes.and_then(|bytes| dimensions(&file.mime_type, &bytes)))
                        })
                } else {
                    upload.inspect(reference, false).await.map(|_| None)
                };
                match checked {
                    Ok(None) => {}
                    Ok(Some(size)) => {
                        let message = field.validation_message("dimensions", DIMENSIONS_MESSAGE);
                        if let Some(message) =
                            check_image(field.state_path(), reference, size, &ratios, message)
                        {
                            return Ok(Some(message));
                        }
                    }
                    Err(error) if matches!(error.status().as_u16(), 403 | 404 | 422) => {
                        return invalid();
                    }
                    Err(error) => return Err(error),
                }
            }
            Ok(None)
        })
    }
}

/// A file upload's settings that closures may decide.
struct Settings {
    multiple: bool,
    min_files: usize,
    max_files: Option<usize>,
    max_parallel_uploads: usize,
    fetch_file_information: bool,
    mime_type_map: BTreeMap<String, String>,
    panel_layout: Option<FileUploadPanelLayout>,
    avatar: bool,
    image: ImageSettings,
}

impl Settings {
    fn maximum(&self) -> usize {
        self.max_files.unwrap_or(if self.multiple { 30 } else { 1 })
    }

    fn problems(&self, upload: &Upload, declaration: Option<&FileUpload>) -> Vec<String> {
        // At startup, unknown flags are false and collections empty, so they cannot trigger
        // a check. Guard any condition where the default itself could cause an error.
        macro_rules! known {
            ($name:ident) => {
                declaration.is_none_or(|field| field.$name.value().is_some())
            };
        }

        let mut problems = Vec::new();
        let types = upload.file_types();
        for (extension, mime_type) in &self.mime_type_map {
            if extension.is_empty()
                || !extension
                    .bytes()
                    .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit())
                || !types.contains(mime_type)
            {
                problems.push("mime_type_map() must map lowercase ASCII alphanumeric extensions to accepted MIME types".to_owned());
                break;
            }
        }
        let maximum_known = known!(max_files) && (self.max_files.is_some() || known!(multiple));
        if self.maximum() == 0 || (known!(multiple) && !self.multiple && self.maximum() != 1) {
            problems
                .push("max_files() must be positive and must be one for a single file".to_owned());
        }
        if self.avatar && maximum_known && self.maximum() > 1 {
            problems.push("avatar() allows at most one file".to_owned());
        }
        if maximum_known && self.min_files > self.maximum() {
            problems.push("min_files() must not exceed max_files()".to_owned());
        }
        if known!(max_parallel_uploads) && self.max_parallel_uploads == 0 {
            problems.push("max_parallel_uploads() must be positive".to_owned());
        }

        let image = &self.image;
        if image
            .aspect_ratios
            .iter()
            .chain(&image.editor_aspect_ratios)
            .any(|ratio| parse_ratio(ratio).is_none())
        {
            problems.push(
                "image aspect ratios must be \"W:H\" with positive, finite numbers".to_owned(),
            );
        }
        if (image.crop || image.open_editor)
            && known!(image_aspect_ratio)
            && image.aspect_ratios.len() != 1
        {
            problems.push("automatically cropping or opening the editor for an aspect ratio requires exactly one image_aspect_ratio()".to_owned());
        }
        if image.editable_svgs
            && ((known!(image_editor) && !image.editor)
                || !types.iter().any(|mime| mime == "image/png"))
        {
            problems.push(
                "editable_svgs(true) requires image_editor(true) and accepting image/png"
                    .to_owned(),
            );
        }
        if image.is_processed()
            && !types
                .iter()
                .all(|mime| IMAGE_TYPES.contains(&mime.as_str()))
        {
            problems.push(
                "browser image processing requires accepting only JPEG, PNG and WebP".to_owned(),
            );
        }
        if image.fill_color.as_deref() == Some("") {
            problems.push("image_editor_empty_fill_color() must not return empty text".to_owned());
        }
        if image.resize_width == Some(0)
            || image.resize_height == Some(0)
            || (known!(image_editor_viewport_width) && image.viewport_width == 0)
            || (known!(image_editor_viewport_height) && image.viewport_height == 0)
        {
            problems.push("resize and viewport dimensions must be positive".to_owned());
        }
        problems
    }
}

#[expect(
    clippy::struct_excessive_bools,
    reason = "the settings map directly to the browser's boolean options"
)]
struct ImageSettings {
    editor: bool,
    circle_cropper: bool,
    editable_svgs: bool,
    orient_from_exif: bool,
    aspect_ratios: Vec<String>,
    crop: bool,
    open_editor: bool,
    editor_aspect_ratios: Vec<String>,
    free_aspect_ratio: bool,
    resize_mode: FileUploadResizeMode,
    resize_width: Option<u32>,
    resize_height: Option<u32>,
    upscale: bool,
    viewport_width: u32,
    viewport_height: u32,
    fill_color: Option<String>,
}

impl ImageSettings {
    /// Whether the browser processes new images before uploading them.
    fn is_processed(&self) -> bool {
        self.editor
            || self.crop
            || self.open_editor
            || self.resize_width.is_some()
            || self.resize_height.is_some()
    }

    fn browser(&self) -> Option<Value> {
        self.is_processed().then(|| {
            json!({
                "imageEditor": self.editor,
                "circleCropper": self.circle_cropper,
                "editableSvgs": self.editable_svgs,
                "orientImagesFromExif": self.orient_from_exif,
                "imageAspectRatio": self.aspect_ratios.first().and_then(|ratio| parse_ratio(ratio)),
                "automaticallyCropImagesToAspectRatio": self.crop,
                "automaticallyOpenImageEditorForAspectRatio": self.open_editor,
                // `null` offers a free crop, listed first.
                "imageEditorAspectRatioOptions": self
                    .free_aspect_ratio
                    .then_some(None)
                    .into_iter()
                    .chain(self.editor_aspect_ratios.iter().map(|ratio| parse_ratio(ratio)))
                    .collect::<Vec<_>>(),
                "automaticallyResizeImagesMode": self.resize_mode,
                "automaticallyResizeImagesToWidth": self.resize_width,
                "automaticallyResizeImagesToHeight": self.resize_height,
                "automaticallyUpscaleImagesWhenResizing": self.upscale,
                "imageEditorViewportWidth": self.viewport_width,
                "imageEditorViewportHeight": self.viewport_height,
                "imageEditorEmptyFillColor": self.fill_color,
            })
        })
    }
}

/// The field's replacements for its policy's settings.
#[derive(Clone, Default)]
struct PolicyOverrides {
    disk: Option<Prop<String>>,
    directory: Option<Prop<String>>,
    accepted_file_types: Option<Vec<String>>,
    max_size: Option<u64>,
    #[expect(
        clippy::option_option,
        reason = "`None` keeps the policy's minimum and `Some(None)` removes it"
    )]
    min_size: Option<Option<u64>>,
    file_name: Option<FileName>,
    open_url: Option<Url>,
    download_url: Option<Url>,
}

impl fmt::Debug for PolicyOverrides {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("PolicyOverrides")
            .field("disk", &self.disk)
            .field("directory", &self.directory)
            .field("accepted_file_types", &self.accepted_file_types)
            .field("max_size", &self.max_size)
            .field("min_size", &self.min_size)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
pub(super) struct Storage {
    store_files: Prop<bool>,
    move_files: Prop<bool>,
    save: Option<SaveFile>,
}

impl Storage {
    pub(super) async fn store_references(
        &self,
        context: Context,
        mut value: Value,
        moves: &mut Vec<UploadMove>,
    ) -> laravel::Result<Value> {
        if !self.store_files.resolve(&context).await? {
            return Ok(value);
        }
        let move_files = self.move_files.resolve(&context).await?;
        // Validation has already checked the entire shape, including named references.
        let files = match &mut value {
            Value::Null => return Ok(value),
            Value::Array(files) => files.as_mut_slice(),
            file => slice::from_mut(file),
        };
        for file in files {
            let reference = match file {
                Value::Object(object) => &mut object["reference"],
                reference => reference,
            };
            let Value::String(reference) = reference else {
                return Err(laravel::Error::msg("expected a validated file reference"));
            };
            // Validation already authorized existing files, and keeping one doesn't
            // require permission to write.
            if !reference.starts_with("tmp:") {
                continue;
            }
            let upload = context.current_upload()?;
            if let Some(save) = &self.save {
                let id = save(context.for_upload(), reference.clone()).await?;
                if id.trim().is_empty() || id.starts_with("tmp:") || id.starts_with("stage:") {
                    return Err(laravel::Error::msg(
                        "save_uploaded_file_using() must return a durable file ID",
                    ));
                }
                *reference = id;
            } else if move_files {
                *reference = upload.persist(reference, Store::Stage(moves)).await?;
            } else {
                *reference = upload.store(reference).await?;
            }
        }
        Ok(value)
    }
}

impl fmt::Debug for Storage {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Storage")
            .field("store_files", &self.store_files)
            .field("move_files", &self.move_files)
            .finish_non_exhaustive()
    }
}

/// Returns `message` when an image doesn't match one of `ratios`, and otherwise records its
/// dimensions for the field's [`Dimensions`] rules.
fn check_image(
    path: &str,
    reference: &str,
    size: Option<(u32, u32)>,
    ratios: &[f64],
    message: String,
) -> Option<String> {
    if !ratios.is_empty()
        && !size.is_some_and(|(width, height)| {
            ratios
                .iter()
                .any(|ratio| matches_ratio(*ratio, width, height))
        })
    {
        return Some(message);
    }
    if laravel::context::Context::current().is_some() {
        laravel::context::add_hidden(
            &checked_image_key(path, reference),
            CheckedImage {
                dimensions: size,
                message,
            },
        );
    }
    None
}

/// Whether `ratios` holds at least one ratio and no empty ones.
fn has_ratios(ratios: &[String]) -> bool {
    !ratios.is_empty() && ratios.iter().all(|ratio| !ratio.is_empty())
}

/// The width divided by the height of a `"W:H"` ratio of unsigned decimal numbers, such as
/// `16:9` or `1.5:1`.
fn parse_ratio(ratio: &str) -> Option<f64> {
    let number = |part: &str| {
        let (whole, fraction) = part.split_once('.').unwrap_or((part, "0"));
        let digits =
            |text: &str| !text.is_empty() && text.bytes().all(|byte| byte.is_ascii_digit());
        if !digits(whole) || !digits(fraction) {
            return None;
        }
        part.parse::<f64>().ok().filter(|number| *number > 0.0)
    };
    let (width, height) = ratio.split_once(':')?;
    let quotient = number(width)? / number(height)?;
    (quotient.is_finite() && quotient > 0.0).then_some(quotient)
}

/// The stored pixel dimensions of a PNG, JPEG or WebP image, without applying EXIF rotation.
fn dimensions(mime_type: &str, bytes: &[u8]) -> Option<(u32, u32)> {
    let format = match mime_type {
        "image/png" => ImageFormat::Png,
        "image/jpeg" => ImageFormat::Jpeg,
        "image/webp" => ImageFormat::WebP,
        _ => return None,
    };
    ImageReader::with_format(Cursor::new(bytes), format)
        .into_dimensions()
        .ok()
        .filter(|(width, height)| *width > 0 && *height > 0)
}

fn matches_ratio(ratio: f64, width: u32, height: u32) -> bool {
    // Allow half a pixel on the short edge, plus floating-point error.
    let width = f64::from(width);
    let height = f64::from(height);
    let difference = if ratio >= 1.0 {
        height - width / ratio
    } else {
        width - height * ratio
    };
    difference.abs() <= 0.500_001
}
