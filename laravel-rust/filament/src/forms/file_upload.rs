use std::collections::{BTreeMap, HashSet};
use std::io::Cursor;
use std::slice;
use std::sync::Arc;

use image::{ImageFormat, ImageReader};
use serde::Serialize;
use serde_json::Value;

use super::{
    BoxFuture, CallbackFuture, Field, FieldBase, FieldName, FieldTransform, ResolvedField,
};
use crate::props::{Prop, Props, non_empty};
use crate::{Context, Upload};

type StoreFile = Arc<dyn Fn(Context, String) -> CallbackFuture<String> + Send + Sync>;

/// How a [`FileUpload`] displays files. Layout doesn't change the value or enable image editing.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FileUploadLayout {
    /// A list of files.
    #[default]
    List,
    /// A grid of files.
    Grid,
    /// A compact avatar.
    Avatar,
}

/// How the browser fits an image to its target dimensions.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FileUploadResizeMode {
    /// Fit within the dimensions while preserving the aspect ratio.
    #[default]
    Contain,
    /// Fill the dimensions by cropping.
    Cover,
    /// Stretch to the dimensions.
    Force,
}

/// PNG, JPEG and WebP settings for [`FileUpload::image`]. The server checks the stored
/// pixel dimensions and required aspect ratio on submission, without applying EXIF rotation.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
#[expect(
    clippy::struct_excessive_bools,
    reason = "the settings map directly to the browser's boolean options"
)]
pub struct FileUploadImage {
    validate_only: bool,
    orient_from_exif: bool,
    editor: bool,
    import_svg: bool,
    crop_only: bool,
    circle: bool,
    aspect_ratio: Option<f64>,
    aspect_ratio_options: Vec<f64>,
    #[serde(skip)]
    min_width: Option<u32>,
    #[serde(skip)]
    max_width: Option<u32>,
    #[serde(skip)]
    min_height: Option<u32>,
    #[serde(skip)]
    max_height: Option<u32>,
    resize_width: Option<u32>,
    resize_height: Option<u32>,
    resize_mode: FileUploadResizeMode,
    upscale: bool,
    viewport_width: u32,
    viewport_height: u32,
    fill_color: Option<String>,
}

impl FileUploadImage {
    /// Accepts images of any aspect ratio without enabling the editor or resizing.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Uploads the original bytes, including EXIF metadata, without browser transformations.
    /// Incompatible with editing, cropping, SVG import, resize targets and fill colors.
    #[must_use]
    pub fn validate_only(mut self, validate_only: bool) -> Self {
        self.validate_only = validate_only;
        self
    }

    /// Applies EXIF orientation during browser transformations by default. Doesn't affect
    /// original bytes in validation-only mode or the server's pixel dimension checks.
    #[must_use]
    pub fn orient_from_exif(mut self, orient: bool) -> Self {
        self.orient_from_exif = orient;
        self
    }

    /// Enables the browser's image editor.
    #[must_use]
    pub fn editor(mut self, editor: bool) -> Self {
        self.editor = editor;
        self
    }

    /// Lets the editor import a local SVG. On confirmation the browser uploads a PNG, never
    /// the SVG. Requires `editor(true)` and an upload accepting `image/png`.
    #[must_use]
    pub fn import_svg(mut self, import_svg: bool) -> Self {
        self.import_svg = import_svg;
        self
    }

    /// Prompts for a one-time crop only when the image doesn't match the required
    /// [`Self::aspect_ratio`]. Requires `editor(false)` and doesn't allow later edits.
    #[must_use]
    pub fn crop_only(mut self, crop_only: bool) -> Self {
        self.crop_only = crop_only;
        self
    }

    /// Uses a circular crop. Set `aspect_ratio(1.0)` for a square image.
    #[must_use]
    pub fn circle(mut self, circle: bool) -> Self {
        self.circle = circle;
        self
    }

    /// Requires a positive, finite width divided by height, or `None` for any ratio.
    #[must_use]
    pub fn aspect_ratio(mut self, ratio: impl Into<Option<f64>>) -> Self {
        self.aspect_ratio = ratio.into();
        self
    }

    /// Replaces the additional ratios for a non-circular editor or validation only.
    /// The editor allows free cropping without [`Self::aspect_ratio`], but validation-only
    /// mode requires it when specifying alternatives.
    #[must_use]
    pub fn aspect_ratio_options(mut self, ratios: impl IntoIterator<Item = f64>) -> Self {
        self.aspect_ratio_options = ratios.into_iter().collect();
        self
    }

    /// Requires at least this many pixels of width on submission, or `None` for no limit.
    #[must_use]
    pub fn min_width(mut self, width: impl Into<Option<u32>>) -> Self {
        self.min_width = width.into();
        self
    }

    /// Allows at most this many pixels of width on submission, or `None` for no limit.
    #[must_use]
    pub fn max_width(mut self, width: impl Into<Option<u32>>) -> Self {
        self.max_width = width.into();
        self
    }

    /// Requires at least this many pixels of height on submission, or `None` for no limit.
    #[must_use]
    pub fn min_height(mut self, height: impl Into<Option<u32>>) -> Self {
        self.min_height = height.into();
        self
    }

    /// Allows at most this many pixels of height on submission, or `None` for no limit.
    #[must_use]
    pub fn max_height(mut self, height: impl Into<Option<u32>>) -> Self {
        self.max_height = height.into();
        self
    }

    /// Sets the browser's target width in pixels, or `None` for no target.
    #[must_use]
    pub fn resize_width(mut self, width: impl Into<Option<u32>>) -> Self {
        self.resize_width = width.into();
        self
    }

    /// Sets the browser's target height in pixels, or `None` for no target.
    #[must_use]
    pub fn resize_height(mut self, height: impl Into<Option<u32>>) -> Self {
        self.resize_height = height.into();
        self
    }

    /// Chooses how to resize the image, [`FileUploadResizeMode::Contain`] by default.
    #[must_use]
    pub fn resize_mode(mut self, mode: FileUploadResizeMode) -> Self {
        self.resize_mode = mode;
        self
    }

    /// Allows resizing to enlarge a smaller image.
    #[must_use]
    pub fn upscale(mut self, upscale: bool) -> Self {
        self.upscale = upscale;
        self
    }

    /// Sets the editor viewport width in pixels, 600 by default.
    #[must_use]
    pub fn viewport_width(mut self, width: u32) -> Self {
        self.viewport_width = width;
        self
    }

    /// Sets the editor viewport height in pixels, 400 by default.
    #[must_use]
    pub fn viewport_height(mut self, height: u32) -> Self {
        self.viewport_height = height;
        self
    }

    /// Sets the browser's background fill color. Empty text clears it.
    #[must_use]
    pub fn fill_color(mut self, color: impl Into<String>) -> Self {
        self.fill_color = non_empty(color.into());
        self
    }

    fn format(mime_type: &str) -> Option<ImageFormat> {
        match mime_type {
            "image/png" => Some(ImageFormat::Png),
            "image/jpeg" => Some(ImageFormat::Jpeg),
            "image/webp" => Some(ImageFormat::WebP),
            _ => None,
        }
    }

    fn accepts(&self, mime_type: &str, bytes: &[u8]) -> bool {
        let Some(format) = Self::format(mime_type) else {
            return false;
        };
        let reader = ImageReader::with_format(Cursor::new(bytes), format);
        let Ok((width, height)) = reader.into_dimensions() else {
            return false;
        };
        if !(self.min_width.unwrap_or(1)..=self.max_width.unwrap_or(u32::MAX)).contains(&width)
            || !(self.min_height.unwrap_or(1)..=self.max_height.unwrap_or(u32::MAX))
                .contains(&height)
        {
            return false;
        }

        // Allow half a pixel on the short edge, plus floating-point error.
        let matches = |ratio: f64| {
            let width = f64::from(width);
            let height = f64::from(height);
            let difference = if ratio >= 1.0 {
                height - width / ratio
            } else {
                width - height * ratio
            };
            difference.abs() <= 0.500_001
        };
        self.aspect_ratio.is_none_or(matches)
            || self.aspect_ratio_options.iter().copied().any(matches)
    }
}

impl Default for FileUploadImage {
    fn default() -> Self {
        Self {
            validate_only: false,
            orient_from_exif: true,
            editor: false,
            import_svg: false,
            crop_only: false,
            circle: false,
            aspect_ratio: None,
            aspect_ratio_options: Vec::new(),
            min_width: None,
            max_width: None,
            min_height: None,
            max_height: None,
            resize_width: None,
            resize_height: None,
            resize_mode: FileUploadResizeMode::Contain,
            upscale: false,
            viewport_width: 600,
            viewport_height: 400,
            fill_color: None,
        }
    }
}

/// A field holding a reference to an authorized temporary or existing file, or an ordered list
/// of references with [`Self::multiple`]. Opt into storage or handle references yourself.
#[derive(Clone, Debug)]
pub struct FileUpload {
    field: FieldBase,
    upload: Option<Upload>,
    mime_type_map: BTreeMap<String, String>,
    multiple: bool,
    min_files: usize,
    max_files: Option<usize>,
    max_parallel_uploads: usize,
    with_file_names: bool,
    fetch_file_information: bool,
    append_files: Prop<bool>,
    reorderable: Prop<bool>,
    removable: Prop<bool>,
    pasteable: Prop<bool>,
    previewable: Prop<bool>,
    openable: Prop<bool>,
    downloadable: Prop<bool>,
    layout: FileUploadLayout,
    placeholder: Prop<String>,
    uploading_message: Prop<String>,
    upload_failed_message: Prop<String>,
    image: Option<FileUploadImage>,
}

field_builders!(FileUpload);

impl FileUpload {
    /// Creates a field for `name`. Set its policy with [`Self::upload`].
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("file-upload", name),
            upload: None,
            mime_type_map: BTreeMap::new(),
            multiple: false,
            min_files: 0,
            max_files: None,
            max_parallel_uploads: 2,
            with_file_names: false,
            fetch_file_information: true,
            append_files: true.into(),
            reorderable: false.into(),
            removable: true.into(),
            pasteable: true.into(),
            previewable: true.into(),
            openable: false.into(),
            downloadable: false.into(),
            layout: FileUploadLayout::List,
            placeholder: "".into(),
            uploading_message: "".into(),
            upload_failed_message: "".into(),
            image: None,
        }
    }

    /// Sets the policy for this field's uploads and existing files.
    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = Some(policy);
        self
    }

    /// Submits disk-relative paths instead of references. Copies new files only after form
    /// validation, before `submit_using()`. `false` restores the default reference behaviour.
    /// Replaces any [`Self::store_file_using`] callback.
    #[must_use]
    pub fn store_files(mut self, store: bool) -> Self {
        self.field.store_uploads = store.then(|| store_references(None));
        self
    }

    /// On form submission, converts each validated temporary reference to a durable ID,
    /// leaving authorized existing IDs untouched. Replaces [`Self::store_files`].
    #[must_use]
    pub fn store_file_using<F, Fut>(mut self, store: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.field.store_uploads = Some(store_references(Some(Arc::new(
            move |context, reference| Box::pin(store(context, reference)),
        ))));
        self
    }

    /// Replaces the browser's extension hints. Map lowercase ASCII letters and digits without
    /// a leading dot to MIME types already accepted by the upload.
    #[must_use]
    pub fn mime_type_map(
        mut self,
        map: impl IntoIterator<Item = (impl Into<String>, impl Into<String>)>,
    ) -> Self {
        self.mime_type_map = map
            .into_iter()
            .map(|(extension, mime_type)| (extension.into(), mime_type.into()))
            .collect();
        self
    }

    /// Submits an ordered list of distinct files instead of one file or `null`.
    #[must_use]
    pub fn multiple(mut self, multiple: bool) -> Self {
        self.multiple = multiple;
        self
    }

    /// Sets the fewest files required on submission, zero by default.
    #[must_use]
    pub fn min_files(mut self, minimum: usize) -> Self {
        self.min_files = minimum;
        self
    }

    /// Sets the most files allowed, one by default, or 30 for a multiple upload.
    #[must_use]
    pub fn max_files(mut self, maximum: impl Into<Option<usize>>) -> Self {
        self.max_files = maximum.into();
        self
    }

    /// Sets the number of concurrent transfers in the browser, two by default.
    #[must_use]
    pub fn max_parallel_uploads(mut self, maximum: usize) -> Self {
        self.max_parallel_uploads = maximum;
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
    pub fn fetch_file_information(mut self, fetch: bool) -> Self {
        self.fetch_file_information = fetch;
        self
    }

    /// Adds new files after the current ones rather than before them, by default.
    #[must_use]
    pub fn append_files(mut self, append: impl Into<Prop<bool>>) -> Self {
        self.append_files = append.into();
        self
    }

    /// Shows reordering controls. The server accepts any order either way.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = reorderable.into();
        self
    }

    /// Shows removal controls by default. Removing a file doesn't delete it from storage.
    #[must_use]
    pub fn removable(mut self, removable: impl Into<Prop<bool>>) -> Self {
        self.removable = removable.into();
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

    /// Offers to open files at their [`Upload::open_url_using`] links or preview links.
    #[must_use]
    pub fn openable(mut self, openable: impl Into<Prop<bool>>) -> Self {
        self.openable = openable.into();
        self
    }

    /// Offers to download files at their [`Upload::download_url_using`] links.
    #[must_use]
    pub fn downloadable(mut self, downloadable: impl Into<Prop<bool>>) -> Self {
        self.downloadable = downloadable.into();
        self
    }

    /// Sets the presentation, [`FileUploadLayout::List`] by default.
    #[must_use]
    pub fn layout(mut self, layout: FileUploadLayout) -> Self {
        self.layout = layout;
        self
    }

    /// Uses the single-file avatar layout with a square, 500-pixel cover crop and no upscaling.
    /// Call [`Self::image`] afterwards to replace the image settings.
    #[must_use]
    pub fn avatar(self) -> Self {
        self.multiple(false)
            .max_files(1)
            .layout(FileUploadLayout::Avatar)
            .image(
                FileUploadImage::new()
                    .aspect_ratio(1.0)
                    .resize_width(500)
                    .resize_height(500)
                    .resize_mode(FileUploadResizeMode::Cover),
            )
    }

    /// Sets the text inviting the user to add files.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Sets the status message during a transfer.
    #[must_use]
    pub fn uploading_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.uploading_message = message.into();
        self
    }

    /// Sets the status message when a transfer fails.
    #[must_use]
    pub fn upload_failed_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.upload_failed_message = message.into();
        self
    }

    /// Replaces the image settings. Limit the upload to PNG, JPEG and WebP files.
    /// Pass `None` to disable image mode.
    #[must_use]
    pub fn image(mut self, image: impl Into<Option<FileUploadImage>>) -> Self {
        self.image = image.into();
        self
    }

    fn maximum(&self) -> usize {
        self.max_files.unwrap_or(if self.multiple { 30 } else { 1 })
    }

    fn upload_problem(&self, upload: &Upload) -> Option<String> {
        for (extension, mime_type) in &self.mime_type_map {
            if extension.is_empty()
                || !extension
                    .bytes()
                    .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit())
                || !upload.mime_types().contains(mime_type)
            {
                return Some("mime_type_map() must map lowercase ASCII alphanumeric extensions to accepted MIME types".to_owned());
            }
        }
        let image = self.image.as_ref()?;
        if upload
            .mime_types()
            .iter()
            .any(|mime| FileUploadImage::format(mime).is_none())
        {
            return Some("image() requires an upload limited to PNG, JPEG and WebP".to_owned());
        }
        if image.import_svg && !upload.mime_types().iter().any(|mime| mime == "image/png") {
            return Some("import_svg(true) requires an upload accepting image/png".to_owned());
        }
        None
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

    fn problems(&self) -> Vec<String> {
        let mut problems = Vec::new();
        match &self.upload {
            Some(upload) => problems.extend(self.upload_problem(upload)),
            None => problems.push("set the file upload policy with upload()".to_owned()),
        }
        if self.maximum() == 0 || (!self.multiple && self.maximum() != 1) {
            problems
                .push("max_files() must be positive and must be one for a single file".to_owned());
        }
        if self.layout == FileUploadLayout::Avatar && self.maximum() > 1 {
            problems.push("the avatar layout allows at most one file".to_owned());
        }
        if self.min_files > self.maximum() {
            problems.push("min_files() must not exceed max_files()".to_owned());
        }
        if self.max_parallel_uploads == 0 {
            problems.push("max_parallel_uploads() must be positive".to_owned());
        }

        let Some(image) = &self.image else {
            return problems;
        };
        if image.validate_only
            && (image.editor
                || image.crop_only
                || image.circle
                || image.import_svg
                || image.resize_width.is_some()
                || image.resize_height.is_some()
                || image.fill_color.is_some())
        {
            problems.push("validate_only(true) cannot be combined with editing, cropping, SVG import, resize targets or fill color".to_owned());
        }
        if image.import_svg && !image.editor {
            problems.push("import_svg(true) requires editor(true)".to_owned());
        }
        if image.crop_only && (image.editor || image.aspect_ratio.is_none()) {
            problems.push("crop_only(true) requires aspect_ratio() and editor(false)".to_owned());
        }
        if image
            .aspect_ratio
            .is_some_and(|ratio| !ratio.is_finite() || ratio <= 0.0)
        {
            problems.push("aspect_ratio() must be positive and finite".to_owned());
        }
        if image.circle && image.aspect_ratio != Some(1.0) {
            problems.push("circle(true) requires aspect_ratio(1.0)".to_owned());
        }
        if !image.aspect_ratio_options.is_empty() {
            if image.validate_only && image.aspect_ratio.is_none() {
                problems.push(
                    "aspect_ratio_options() requires aspect_ratio() with validate_only(true)"
                        .to_owned(),
                );
            } else if !image.validate_only && (!image.editor || image.circle) {
                problems.push(
                    "aspect_ratio_options() requires editor(true) without circle(true)".to_owned(),
                );
            }
        }
        if image
            .aspect_ratio_options
            .iter()
            .any(|ratio| !ratio.is_finite() || *ratio <= 0.0)
        {
            problems.push("aspect_ratio_options() must be positive and finite".to_owned());
        }
        for (dimension, minimum, maximum) in [
            ("width", image.min_width, image.max_width),
            ("height", image.min_height, image.max_height),
        ] {
            if minimum == Some(0) || maximum == Some(0) {
                problems.push(format!(
                    "min_{dimension}() and max_{dimension}() must be positive"
                ));
            } else if minimum.unwrap_or(1) > maximum.unwrap_or(u32::MAX) {
                problems.push(format!(
                    "min_{dimension}() must not exceed max_{dimension}()"
                ));
            }
        }
        if image.resize_width == Some(0)
            || image.resize_height == Some(0)
            || image.viewport_width == 0
            || image.viewport_height == 0
        {
            problems.push("resize and viewport dimensions must be positive".to_owned());
        }
        problems
    }

    fn upload_policy(&self) -> Option<&Upload> {
        self.upload.as_ref()
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let definition = context.current_upload()?.definition();
            Props::new()
                .insert("direct", definition.is_direct())
                .insert("acceptedMimeTypes", definition.mime_types())
                .insert("mimeTypeMap", &self.mime_type_map)
                .insert("minBytes", definition.byte_minimum())
                .insert("maxBytes", definition.byte_limit())
                .insert("chunkBytes", definition.chunk_size())
                .insert("multiple", self.multiple)
                .insert("minFiles", self.min_files)
                .insert("maxFiles", self.maximum())
                .insert("maxParallelUploads", self.max_parallel_uploads)
                .insert("withFileNames", self.with_file_names)
                .insert("fetchFileInformation", self.fetch_file_information)
                .insert("layout", self.layout)
                .insert("image", &self.image)
                .prop("appendFiles", &self.append_files, context)
                .await?
                .prop("reorderable", &self.reorderable, context)
                .await?
                .prop("removable", &self.removable, context)
                .await?
                .prop("pasteable", &self.pasteable, context)
                .await?
                .prop("previewable", &self.previewable, context)
                .await?
                .prop("openable", &self.openable, context)
                .await?
                .prop("downloadable", &self.downloadable, context)
                .await?
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop_map(
                    "uploadingMessage",
                    &self.uploading_message,
                    context,
                    non_empty,
                )
                .await?
                .prop_map(
                    "uploadFailedMessage",
                    &self.upload_failed_message,
                    context,
                    non_empty,
                )
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        self.browser_state(context, Value::Null)
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(if self.multiple && value.is_null() {
                Value::Array(Vec::new())
            } else {
                value
            })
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
            let upload = context.current_upload()?;
            let invalid = || {
                Ok(Some(field.validation_message(
                    "file",
                    "The selected :attribute is invalid.",
                )))
            };
            let files = match value {
                Value::Array(files) if self.multiple => files.as_slice(),
                _ if self.multiple => return invalid(),
                Value::Null => &[],
                file => slice::from_ref(file),
            };
            if files.is_empty() && field.is_required() {
                return Ok(field.required_error(value));
            }
            if files.len() < self.min_files {
                return Ok(Some(
                    field
                        .validation_message(
                            "min_files",
                            "The :attribute field must have at least :min files.",
                        )
                        .replace(":min", &self.min_files.to_string()),
                ));
            }
            if files.len() > self.maximum() {
                return Ok(Some(
                    field
                        .validation_message(
                            "max_files",
                            "The :attribute field must not have more than :max files.",
                        )
                        .replace(":max", &self.maximum().to_string()),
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

            for reference in references {
                let valid = if let Some(image) = &self.image {
                    upload
                        .read(reference)
                        .await
                        .map(|(file, bytes)| image.accepts(&file.mime_type, &bytes))
                } else {
                    upload.inspect(reference, false).await.map(|_| true)
                };
                match valid {
                    Ok(true) => {}
                    Ok(false) => {
                        return Ok(Some(field.validation_message(
                            "dimensions",
                            "The :attribute field has invalid image dimensions.",
                        )));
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

fn store_references(custom: Option<StoreFile>) -> FieldTransform {
    FieldTransform::new(move |context, mut value| {
        let custom = custom.clone();
        async move {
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
                // Keeping an already authorized ID doesn't require permission to write.
                if custom.is_some() && !reference.starts_with("tmp:") {
                    continue;
                }
                let upload = context.current_upload()?;
                if let Some(store) = &custom {
                    let id = store(context.for_upload(), reference.clone()).await?;
                    if id.trim().is_empty() || id.starts_with("tmp:") || id.starts_with("stage:") {
                        return Err(laravel::Error::msg(
                            "store_file_using() must return a durable file ID",
                        ));
                    }
                    *reference = id;
                } else {
                    *reference = upload.store(reference).await?;
                }
            }
            Ok(value)
        }
    })
}
