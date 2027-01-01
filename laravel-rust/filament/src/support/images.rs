//! The image settings and storage access that image entries share with other components that
//! display stored images.

use std::collections::BTreeMap;
use std::future::Future;

use jiff::Timestamp;
use laravel::storage;
use serde_json::Value;

use crate::props::{Prop, Props, attributes, non_empty};
use crate::schemas::ImageDimension;
use crate::{Context, Visibility};

/// The disk images are read from without `disk()`, as file uploads store them.
const DEFAULT_DISK: &str = "local";

/// Adds the image setters to `$owner`, with its generic parameters first when it has any, whose
/// `$settings()` method returns its [`ImageSettings`]. `$state` links to the [`Context`] method
/// that each image's callbacks read the image from.
macro_rules! image_builders {
    (<$($generic:ident),*> $owner:ty, $settings:ident, $state:literal) => {
        impl<$($generic),*> $owner {
            /// Sets the disk that stores the images, `local` by default: a name or a closure,
            /// not an expression. A callback reads the image with
            #[doc = concat!(" ", $state, ".")]
            #[must_use]
            pub fn disk(mut self, disk: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$settings().disk = Some(disk.into());
                self
            }

            /// Sets whether the images are shown through permanent or temporary URLs, without
            /// changing how they are stored. Defaults to [`Visibility::Public`](crate::Visibility::Public)
            /// on the `public` disk and [`Visibility::Private`](crate::Visibility::Private) on others.
            #[must_use]
            pub fn visibility(
                mut self,
                visibility: impl Into<$crate::props::Prop<$crate::Visibility>>,
            ) -> Self {
                self.$settings().visibility = Some(visibility.into());
                self
            }

            /// Sets whether a stored image is only shown when its file exists. Defaults to `true`.
            #[must_use]
            pub fn check_file_existence(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.$settings().check_file_existence = condition.into();
                self
            }

            /// Sets the width of each image in pixels or CSS units, from a value, callback or
            /// expression.
            #[must_use]
            pub fn image_width(
                mut self,
                width: impl Into<$crate::props::Prop<$crate::schemas::ImageDimension>>,
            ) -> Self {
                self.$settings().image_width = Some(width.into());
                self
            }

            /// Sets the height of each image in pixels or CSS units, from a value, callback or
            /// expression.
            #[must_use]
            pub fn image_height(
                mut self,
                height: impl Into<$crate::props::Prop<$crate::schemas::ImageDimension>>,
            ) -> Self {
                self.$settings().image_height = Some(height.into());
                self
            }

            /// Sets both dimensions of each image to the same value, callback or expression.
            #[must_use]
            pub fn image_size(
                self,
                size: impl Into<$crate::props::Prop<$crate::schemas::ImageDimension>>,
            ) -> Self {
                let size = size.into();
                self.image_width(size.clone()).image_height(size)
            }

            /// Sets whether each image is fully rounded.
            #[must_use]
            pub fn circular(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.$settings().circular = condition.into();
                self
            }

            /// Sets whether each image has a 1:1 aspect ratio.
            #[must_use]
            pub fn square(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.$settings().square = condition.into();
                self
            }

            /// Sets whether the images overlap as a stack.
            #[must_use]
            pub fn stacked(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.$settings().stacked = condition.into();
                self
            }

            /// Sets the alternative text of each image: text or a closure that reads the image
            #[doc = concat!(" with ", $state, ". Without it, images")]
            /// are decorative.
            #[must_use]
            pub fn alt(mut self, alt: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$settings().alt = Some(alt.into());
                self
            }

            /// Sets the URL shown for an empty state and for each image whose file is missing
            /// or can't be signed: text or a closure that reads the image with
            #[doc = concat!(" ", $state, ".")]
            #[must_use]
            pub fn default_image_url(
                mut self,
                url: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.$settings().default_image_url = Some(url.into());
                self
            }

            /// Shows at most `limit` images, a number or a closure that reads every image with
            #[doc = concat!(" ", $state, ". Hidden images get no URL.")]
            #[must_use]
            pub fn limit(mut self, limit: impl Into<$crate::props::Prop<usize>>) -> Self {
                self.$settings().limit = Some(limit.into());
                self
            }

            /// Sets whether the number of images the [`limit()`](Self::limit) hides is shown
            /// after the images.
            #[must_use]
            pub fn limited_remaining_text(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.$settings().limited_remaining_text = condition.into();
                self
            }

            /// Sets the tooltip of the number of hidden images: text or a closure that reads
            #[doc = concat!(" every image with ", $state, ".")]
            #[must_use]
            pub fn limited_remaining_text_tooltip(
                mut self,
                tooltip: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.$settings().limited_remaining_text_tooltip = Some(tooltip.into());
                self
            }

            /// Sets HTML attributes for each `<img>` element, replacing those set before: fixed
            /// attributes or a closure that reads the image with
            #[doc = concat!(" ", $state, ". Event handlers and the")]
            /// attributes the image sets itself, such as `src` and `alt`, are ignored.
            #[must_use]
            pub fn extra_img_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<::std::collections::BTreeMap<String, ::serde_json::Value>>,
                >,
            ) -> Self {
                self.$settings().extra_img_attributes = vec![attributes.into()];
                self
            }

            /// Adds HTML attributes for each `<img>` element to those set before. A later
            /// `class` joins an earlier one, and `false` or `null` removes one.
            #[must_use]
            pub fn merge_extra_img_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<::std::collections::BTreeMap<String, ::serde_json::Value>>,
                >,
            ) -> Self {
                self.$settings()
                    .extra_img_attributes
                    .push(attributes.into());
                self
            }
        }
    };
    ($owner:ty, $settings:ident, $state:literal) => {
        $crate::support::images::image_builders!(<> $owner, $settings, $state);
    };
}
pub(crate) use image_builders;

/// Which private paths may be signed, so a temporary URL is never created for a path only the
/// browser supplied.
#[derive(Clone, Copy, Debug)]
pub(crate) enum Signing<'a> {
    /// Every path, since the server read them all.
    Any,
    /// Only the path the server filled into the field at this state path, which the entry previews.
    Filled(&'a str),
}

impl Signing<'_> {
    async fn allows(self, context: &Context, path: &str) -> laravel::Result<bool> {
        match (self, &context.filled) {
            (Self::Any, _) => Ok(true),
            (Self::Filled(_), None) => Ok(false),
            (Self::Filled(field), Some(filled)) => {
                let values = (filled.0)().await?;
                let (filled, _) = context.with_state(values).entry_state_at(field);
                Ok(filled.as_str() == Some(path))
            }
        }
    }
}

#[derive(Clone, Debug)]
pub(crate) struct ImageSettings {
    pub(crate) disk: Option<Prop<String>>,
    pub(crate) visibility: Option<Prop<Visibility>>,
    pub(crate) check_file_existence: Prop<bool>,
    pub(crate) image_width: Option<Prop<ImageDimension>>,
    pub(crate) image_height: Option<Prop<ImageDimension>>,
    pub(crate) circular: Prop<bool>,
    pub(crate) square: Prop<bool>,
    pub(crate) stacked: Prop<bool>,
    pub(crate) alt: Option<Prop<String>>,
    pub(crate) default_image_url: Option<Prop<String>>,
    pub(crate) limit: Option<Prop<usize>>,
    pub(crate) limited_remaining_text: Prop<bool>,
    pub(crate) limited_remaining_text_tooltip: Option<Prop<String>>,
    pub(crate) extra_img_attributes: Vec<Prop<BTreeMap<String, Value>>>,
}

impl ImageSettings {
    /// Whether any setting is an application callback, which may read the record.
    pub(crate) fn uses_callbacks(&self) -> bool {
        fn callback<T: Clone + Send + 'static>(setting: Option<&Prop<T>>) -> bool {
            setting.is_some_and(|setting| !setting.is_local())
        }

        [
            &self.disk,
            &self.alt,
            &self.default_image_url,
            &self.limited_remaining_text_tooltip,
        ]
        .into_iter()
        .any(|setting| callback(setting.as_ref()))
            || callback(self.visibility.as_ref())
            || callback(self.image_width.as_ref())
            || callback(self.image_height.as_ref())
            || callback(self.limit.as_ref())
            || [
                &self.check_file_existence,
                &self.circular,
                &self.square,
                &self.stacked,
                &self.limited_remaining_text,
            ]
            .into_iter()
            .any(|setting| !setting.is_local())
            || self
                .extra_img_attributes
                .iter()
                .any(|setting| !setting.is_local())
    }

    /// Each image is resolved on the server, so only the display settings may be expressions.
    pub(crate) fn expression_problem(&self) -> Option<&'static str> {
        let expression = |setting: Option<&Prop<String>>| setting.is_some_and(Prop::is_expression);

        [
            (
                expression(self.disk.as_ref())
                    || self.visibility.as_ref().is_some_and(Prop::is_expression)
                    || self.check_file_existence.is_expression(),
                "an image's disk(), visibility() and check_file_existence() take values or closures, not expressions",
            ),
            (
                expression(self.alt.as_ref())
                    || expression(self.default_image_url.as_ref())
                    || self
                        .extra_img_attributes
                        .iter()
                        .any(Prop::is_expression),
                "an image's alt(), default_image_url() and extra_img_attributes() take values or closures, not expressions",
            ),
            (
                self.limit.as_ref().is_some_and(Prop::is_expression)
                    || self.limited_remaining_text.is_expression()
                    || expression(self.limited_remaining_text_tooltip.as_ref()),
                "an image's limit settings take values or closures, not expressions",
            ),
        ]
        .into_iter()
        .find_map(|(problem, message)| problem.then_some(message))
    }

    /// The state as a list of path or URL strings, without blank ones, or `null` without any.
    /// An object is usually a record, so only a list holds several images.
    pub(crate) fn normalize(state: Value) -> laravel::Result<Value> {
        let items = match state {
            Value::Array(items) => items,
            state => vec![state],
        };
        let mut images = Vec::with_capacity(items.len());
        for item in items {
            match item {
                Value::Null => {}
                Value::String(text) if text.trim().is_empty() => {}
                Value::String(text) => images.push(Value::String(text)),
                _ => {
                    return Err(laravel::Error::msg("an image must be a path or URL string"));
                }
            }
        }
        Ok(if images.is_empty() {
            Value::Null
        } else {
            Value::Array(images)
        })
    }

    /// The display settings and the `images` up to the limit, from the list that
    /// [`Self::normalize`] made. `at` returns the context whose state is one image, or `null`
    /// for the default image, and `item` adds each image's own props, such as its tooltip and link.
    pub(crate) async fn props<F, Fut>(
        &self,
        props: Props,
        context: &Context,
        images: &[Value],
        at: fn(&Context, &Value) -> Context,
        signing: Signing<'_>,
        item: F,
    ) -> laravel::Result<Props>
    where
        F: Fn(Props, Context) -> Fut,
        Fut: Future<Output = laravel::Result<Props>>,
    {
        let mut props = props
            .insert("imageWidth", Value::Null)
            .insert("imageHeight", Value::Null);
        if let Some(width) = &self.image_width {
            props = props
                .prop_map("imageWidth", width, context, dimension)
                .await?;
        }
        if let Some(height) = &self.image_height {
            props = props
                .prop_map("imageHeight", height, context, dimension)
                .await?;
        }
        let props = props
            .prop("circular", &self.circular, context)
            .await?
            .prop("square", &self.square, context)
            .await?
            .prop("stacked", &self.stacked, context)
            .await?;

        if images.is_empty() {
            let context = at(context, &Value::Null);
            let mut items = Vec::new();
            if let Some(url) = self.default_image_url(&context).await? {
                items.push(self.item(url, context, &item).await?);
            }
            return Ok(props.insert("items", items));
        }

        let limit = match &self.limit {
            Some(limit) => Some(limit.resolve(context).await?),
            None => None,
        };
        if limit == Some(0) {
            return Err(laravel::Error::msg(
                "an image limit must be a positive integer",
            ));
        }
        let shown = limit.map_or(images.len(), |limit| limit.min(images.len()));
        let mut items = Vec::with_capacity(shown);
        for image in &images[..shown] {
            let Value::String(path) = image else {
                continue;
            };
            let image_context = at(context, image);
            let url = match self.url(&image_context, path, signing).await? {
                Some(url) => Some(url),
                None => self.default_image_url(&image_context).await?,
            };
            if let Some(url) = url {
                items.push(self.item(url, image_context, &item).await?);
            }
        }
        let mut props = props.insert("items", items);

        let remaining = images.len() - shown;
        if remaining > 0 && self.limited_remaining_text.resolve(context).await? {
            let tooltip = match &self.limited_remaining_text_tooltip {
                Some(tooltip) => non_empty(tooltip.resolve(context).await?),
                None => None,
            };
            props = props
                .insert("limitedRemainingCount", remaining)
                .insert("limitedRemainingTextTooltip", tooltip);
        }
        Ok(props)
    }

    /// The URL that displays the image at `path`, or `None` when it can't be shown. A private
    /// file that can't be signed isn't shown, rather than falling back to a permanent URL.
    async fn url(
        &self,
        context: &Context,
        path: &str,
        signing: Signing<'_>,
    ) -> laravel::Result<Option<String>> {
        if ["http://", "https://", "data:image/"]
            .into_iter()
            .any(|prefix| {
                path.get(..prefix.len())
                    .is_some_and(|start| start.eq_ignore_ascii_case(prefix))
            })
        {
            return Ok(Some(path.to_owned()));
        }

        let name = match &self.disk {
            Some(disk) => disk.resolve(context).await?,
            None => DEFAULT_DISK.to_owned(),
        };
        if name.trim().is_empty() {
            return Err(laravel::Error::msg("the image disk must be a disk name"));
        }
        let visibility = match &self.visibility {
            Some(visibility) => visibility.resolve(context).await?,
            None if name == "public" => Visibility::Public,
            None => Visibility::Private,
        };
        let private = visibility == Visibility::Private;
        if private && !signing.allows(context, path).await? {
            return Ok(None);
        }

        let disk = storage::disk(&name)?;
        if self.check_file_existence.resolve(context).await?
            && !disk.exists(path).await.unwrap_or(false)
        {
            return Ok(None);
        }
        let url = if private {
            disk.temporary_url(path, expiration()).await
        } else {
            disk.url(path).await
        };
        Ok(url.ok().filter(|url| !url.trim().is_empty()))
    }

    async fn default_image_url(&self, context: &Context) -> laravel::Result<Option<String>> {
        let Some(url) = &self.default_image_url else {
            return Ok(None);
        };
        let url = url.resolve(context).await?;
        Ok((!url.trim().is_empty()).then_some(url))
    }

    async fn item<F, Fut>(&self, url: String, context: Context, item: &F) -> laravel::Result<Value>
    where
        F: Fn(Props, Context) -> Fut,
        Fut: Future<Output = laravel::Result<Props>>,
    {
        let alt = match &self.alt {
            Some(alt) => alt.resolve(&context).await?,
            None => String::new(),
        };
        let attributes =
            attributes(&self.extra_img_attributes, None, &context, context.state()).await?;
        let mut props = item(Props::new().insert("src", url).insert("alt", alt), context).await?;
        if !attributes.is_empty() {
            props = props.insert("extraImgAttributes", attributes);
        }
        Ok(Value::Object(props.values))
    }
}

impl Default for ImageSettings {
    fn default() -> Self {
        Self {
            disk: None,
            visibility: None,
            check_file_existence: true.into(),
            image_width: None,
            image_height: None,
            circular: false.into(),
            square: false.into(),
            stacked: false.into(),
            alt: None,
            default_image_url: None,
            limit: None,
            limited_remaining_text: false.into(),
            limited_remaining_text_tooltip: None,
            extra_img_attributes: Vec::new(),
        }
    }
}

/// A dimension, or `None` for an empty CSS one.
fn dimension(dimension: ImageDimension) -> Option<ImageDimension> {
    match dimension {
        ImageDimension::Css(text) if text.is_empty() => None,
        dimension => Some(dimension),
    }
}

/// 30 minutes from now, rounded up to the end of that hour, so repeated renders share a URL.
fn expiration() -> Timestamp {
    let seconds = laravel::now().timestamp().as_second() + 30 * 60;
    Timestamp::from_second(seconds - seconds.rem_euclid(3600) + 3599).unwrap_or(Timestamp::MAX)
}
