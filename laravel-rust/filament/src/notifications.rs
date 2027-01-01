//! Popup, broadcast and database notifications.

pub(crate) mod broadcast;
mod destination;

use std::collections::HashSet;

use laravel::http::Request;
use serde::{Serialize, Serializer};
use serde_json::Value;

use crate::actions::Action;
use crate::props::Prop;
use crate::{Alignment, Color, Context, HtmlString, VerticalAlignment};

pub use destination::{Destination, Recipients};
pub(crate) use destination::{Recipient, identify, token};

const MAILBOX: &str = "filament.notifications";

/// Plain text or explicitly marked HTML, sanitized by the browser.
#[derive(Clone, Debug, Serialize)]
#[serde(untagged)]
pub enum Text {
    /// Display the string literally.
    Plain(String),
    /// Allow inline markup, including links.
    Html(HtmlString),
}

impl From<&str> for Text {
    fn from(text: &str) -> Self {
        Self::Plain(text.to_owned())
    }
}

impl From<String> for Text {
    fn from(text: String) -> Self {
        Self::Plain(text)
    }
}

impl From<HtmlString> for Text {
    fn from(text: HtmlString) -> Self {
        Self::Html(text)
    }
}

/// The default icon, icon color and announcement priority.
#[derive(Clone, Copy, Debug, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Status {
    /// An operation completed successfully.
    Success,
    /// An informational message.
    Info,
    /// A problem that needs attention.
    Warning,
    /// An error announced immediately.
    Danger,
}

/// A reusable message. Serialization includes only the content, without its actions.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
#[must_use]
pub struct Notification {
    #[serde(skip)]
    id: Option<String>,
    #[serde(skip)]
    persistent: bool,
    #[serde(serialize_with = "require_title")]
    title: Option<Text>,
    #[serde(skip_serializing_if = "Option::is_none")]
    body: Option<Text>,
    #[serde(skip_serializing_if = "Option::is_none")]
    status: Option<Status>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_color: Option<Color>,
    #[serde(skip_serializing_if = "Option::is_none")]
    color: Option<Color>,
    #[serde(skip)]
    actions: Vec<Action>,
}

#[expect(
    clippy::ref_option,
    reason = "Serde passes the field by reference to `serialize_with`."
)]
fn require_title<S: Serializer>(title: &Option<Text>, serializer: S) -> Result<S::Ok, S::Error> {
    title
        .as_ref()
        .ok_or_else(|| serde::ser::Error::custom("a notification requires a title"))?
        .serialize(serializer)
}

impl Notification {
    /// Creates a message. Set its title before sending it.
    pub fn new() -> Self {
        Self::default()
    }

    /// Replaces an open popup with the same ID. Blank IDs are generated on send.
    pub fn id(mut self, id: impl Into<String>) -> Self {
        self.id = Some(id.into()).filter(|value| !value.trim().is_empty());
        self
    }

    /// Sets the required heading.
    pub fn title(mut self, title: impl Into<Text>) -> Self {
        self.title = Some(title.into());
        self
    }

    /// Adds details below the heading.
    pub fn body(mut self, body: impl Into<Text>) -> Self {
        self.body = Some(body.into());
        self
    }

    /// Sets the default icon, icon color and announcement priority.
    pub fn status(mut self, status: Status) -> Self {
        self.status = Some(status);
        self
    }

    /// Marks the message as a success.
    pub fn success(self) -> Self {
        self.status(Status::Success)
    }

    /// Marks the message as informational.
    pub fn info(self) -> Self {
        self.status(Status::Info)
    }

    /// Marks the message as a warning.
    pub fn warning(self) -> Self {
        self.status(Status::Warning)
    }

    /// Marks the message as an error.
    pub fn danger(self) -> Self {
        self.status(Status::Danger)
    }

    /// Overrides the status icon.
    pub fn icon(mut self, icon: impl Into<String>) -> Self {
        self.icon = Some(icon.into());
        self
    }

    /// Overrides the status icon's color.
    pub fn icon_color(mut self, color: Color) -> Self {
        self.icon_color = Some(color);
        self
    }

    /// Tints the background independently of the status.
    pub fn color(mut self, color: Color) -> Self {
        self.color = Some(color);
        self
    }

    /// Keeps the popup open until dismissed.
    pub fn persistent(mut self, persistent: bool) -> Self {
        self.persistent = persistent;
        self
    }

    /// Adds [actions](Action) below the content, replacing those set before. Each opens a URL,
    /// runs an action on a page or dispatches a browser event, and renders as a small link
    /// unless it sets a trigger.
    pub fn actions(mut self, actions: impl IntoIterator<Item = Action>) -> Self {
        self.actions = actions.into_iter().collect();
        self
    }

    pub(crate) fn or_status(mut self, status: Status) -> Self {
        self.status.get_or_insert(status);
        self
    }

    /// The content, with the buttons the sender can see in `context`.
    pub(crate) async fn content(&self, context: &Context) -> laravel::Result<Value> {
        let mut data = serde_json::to_value(self)?;
        if self.actions.is_empty() {
            return Ok(data);
        }

        let mut actions = Vec::with_capacity(self.actions.len());
        let mut names = HashSet::new();
        for action in &self.actions {
            // Visibility is checked once, when sending. Using a button checks access again.
            if action.is_hidden_from_notification(context).await? {
                continue;
            }
            if !names.insert(action.name()) {
                return Err(laravel::Error::msg(format!(
                    "a notification has more than one button named \"{}\"",
                    action.name()
                )));
            }
            let props = action.notification_props(context).await?;
            actions.push(props);
        }
        if !actions.is_empty() {
            data["actions"] = Value::Array(actions);
        }
        Ok(data)
    }

    pub(crate) async fn popup(&self, context: &Context) -> laravel::Result<Value> {
        Ok(self.with_popup_settings(self.content(context).await?))
    }

    /// The popup without an ID, for a test to compare with the popups an action sent.
    ///
    /// # Panics
    ///
    /// Panics for a notification with actions or invalid content.
    pub(crate) fn test_popup(&self) -> Value {
        assert!(
            self.actions.is_empty(),
            "compare a notification with actions by its title"
        );
        let mut popup = self.with_popup_settings(serde_json::to_value(self).expect("valid popup"));
        popup.as_object_mut().expect("popup").remove("id");
        popup
    }

    fn with_popup_settings(&self, mut data: Value) -> Value {
        if let Some(id) = &self.id {
            data["id"] = Value::String(id.clone());
        }
        if self.persistent {
            data["persistent"] = Value::Bool(true);
        }
        data
    }

    /// Queues a popup for the method response or next panel page.
    ///
    /// # Errors
    /// Returns an error for missing titles, invalid content or buttons, or a missing session.
    pub async fn send(&self, request: &Request) -> laravel::Result<()> {
        self.send_in(request, &Context::current()).await
    }

    /// Queues a popup with the buttons the sender can see in `context`.
    pub(crate) async fn send_in(
        &self,
        request: &Request,
        context: &Context,
    ) -> laravel::Result<()> {
        let mut data = self.popup(context).await?;
        if self.id.is_none() {
            data["id"] = Value::String(laravel::str::random(32));
        }
        let session = request.session()?;
        let mut pending = session.get::<Vec<Value>>(MAILBOX).unwrap_or_default();
        pending.push(data);
        session.put(MAILBOX, pending);
        Ok(())
    }
}

impl From<Notification> for Prop<Notification> {
    fn from(notification: Notification) -> Self {
        Self::fixed(notification)
    }
}

impl Prop<Notification> {
    /// The popup an action or form sends as its feedback in `context`.
    pub(crate) async fn popup(&self, context: &Context) -> laravel::Result<Value> {
        self.resolve(context).await?.popup(context).await
    }
}

pub(crate) fn pull(request: &Request) -> Option<Vec<Value>> {
    request.session().ok()?.pull(MAILBOX)
}

#[derive(Clone, Copy, Default, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Settings {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub duration: Option<u32>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub alignment: Option<Alignment>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub vertical_alignment: Option<VerticalAlignment>,
}
