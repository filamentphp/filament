use std::fmt;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use super::text::Content;
use super::{
    Component, CustomComponent, EmptyState, EmptyStateContent, EmptyStateSource, Inner, TextContent,
};
use crate::forms::CallbackFuture;
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, HtmlString};

const EMPTY_HEADING: &str = "filament-widgets::chart.empty.heading";

/// A Chart.js plot in a page or form. Lazy loading and polling target only the plot,
/// not the heading or the actions in the empty state.
#[derive(Clone, Debug)]
pub struct Chart {
    component: CustomComponent,
    frame: Frame,
    plot: Plot,
}

crate::component_builders!(Chart);

impl Chart {
    /// Creates a `line`, `bar`, `pie`, `doughnut`, `scatter`, `bubble`, `radar` or `polarArea`
    /// chart. A callback may choose the type on each read.
    #[must_use]
    pub fn new(chart_type: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("chart", ()),
            frame: Frame {
                heading: None,
                description: None,
                collapsible: false.into(),
            },
            plot: Plot {
                chart_type: chart_type.into(),
                data: json!({}).into(),
                color: Color::Primary.into(),
                max_height: None,
                options: None,
                assistive_content: None,
                empty: None,
            },
        }
    }

    /// Sets the heading to plain text, an [`HtmlString`] or a callback returning either.
    /// When a key is needed, a fixed plain heading and the state path supply it by default.
    #[must_use]
    pub fn heading<Kind>(mut self, heading: impl Into<TextContent<Kind>>) -> Self {
        self.frame.heading = Some(heading.into().0);
        self
    }

    /// Removes the heading.
    #[must_use]
    pub fn without_heading(mut self) -> Self {
        self.frame.heading = None;
        self
    }

    /// Sets the text below the heading, as [`Self::heading`] takes it.
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.frame.description = Some(description.into().0);
        self
    }

    /// Removes the description.
    #[must_use]
    pub fn without_description(mut self) -> Self {
        self.frame.description = None;
        self
    }

    /// Lets users collapse the plot. Defaults to false.
    #[must_use]
    pub fn collapsible(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.frame.collapsible = condition.into();
        self
    }

    /// Sets the default color for datasets without their own colors. Defaults to primary.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.plot.color = color.into();
        self
    }

    /// Limits the plot's height to a CSS length, such as `18rem`.
    #[must_use]
    pub fn max_height(mut self, height: impl Into<Prop<String>>) -> Self {
        self.plot.max_height = Some(height.into());
        self
    }

    /// Removes the maximum height.
    #[must_use]
    pub fn without_max_height(mut self) -> Self {
        self.plot.max_height = None;
        self
    }

    /// Sets a Chart.js data object or a callback that loads it once per plot read.
    #[must_use]
    pub fn data(mut self, data: impl Into<Prop<Value>>) -> Self {
        self.plot.data = data.into();
        self
    }

    /// Sets a Chart.js options object. A callback may also read the resolved data.
    #[must_use]
    pub fn options<Kind>(mut self, options: impl Into<ChartSetting<Value, Kind>>) -> Self {
        self.plot.options = Some(options.into().0);
        self
    }

    /// Restores the default chart options.
    #[must_use]
    pub fn without_options(mut self) -> Self {
        self.plot.options = None;
        self
    }

    /// Replaces the automatic screen reader summary with text or an [`HtmlString`].
    /// A callback may also read the resolved data.
    #[must_use]
    pub fn chart_assistive_content<Kind>(
        mut self,
        content: impl Into<ChartSetting<ChartAssistiveContent, Kind>>,
    ) -> Self {
        self.plot.assistive_content = Some(content.into().0);
        self
    }

    /// Restores the automatic screen reader summary.
    #[must_use]
    pub fn without_chart_assistive_content(mut self) -> Self {
        self.plot.assistive_content = None;
        self
    }

    /// Shows the empty state instead of the plot. A callback may also read the resolved data.
    #[must_use]
    pub fn empty<Kind>(mut self, condition: impl Into<ChartSetting<bool, Kind>>) -> Self {
        self.plot.empty = Some(condition.into().0);
        self
    }

    /// Restores the default test: the data object has no properties.
    #[must_use]
    pub fn without_empty_condition(mut self) -> Self {
        self.plot.empty = None;
        self
    }

    /// Replaces the empty state with a component or customizes the default [`EmptyState`].
    /// Authorize its actions independently of whether the chart is empty.
    #[must_use]
    pub fn empty_state<Kind>(mut self, content: impl Into<EmptyStateContent<Kind>>) -> Self {
        self.component = match content.into().0 {
            EmptyStateSource::Fixed(content) => self.component.slot("emptyState", [content]),
            EmptyStateSource::Using(configure) => {
                self.component.slot("emptyState", move |context: Context| {
                    let default = EmptyState::new(crate::localization::get(EMPTY_HEADING))
                        .icon("schemas::chart.empty-state")
                        .icon_color(Color::Gray)
                        .contained(false);
                    let component = configure(context, default);
                    async move { Ok([component.await?]) }
                })
            }
        };
        self
    }

    /// Restores the default empty state.
    #[must_use]
    pub fn without_empty_state(mut self) -> Self {
        self.component = self.component.without_slot("emptyState");
        self
    }
}

impl From<Chart> for Component {
    fn from(chart: Chart) -> Self {
        let Chart {
            mut component,
            frame,
            plot,
        } = chart;
        component.assert_leaf(&["emptyState"]);
        component.field_restriction = Some("a chart empty state");
        let nested = component
            .nested_state_path()
            .is_some_and(|path| !path.is_empty());
        if nested {
            for slot in &mut component.slots {
                if let Inner::Node(node) = Arc::make_mut(&mut slot.0) {
                    in_chart_scope(&mut node.schema);
                }
            }
        }

        let needs_key = component.needs_key();
        if needs_key && let Some(Content::Plain(heading)) = &frame.heading {
            component.infer_key_from_heading(heading);
        }

        let has_expression = frame.collapsible.is_expression()
            || [&frame.heading, &frame.description]
                .into_iter()
                .flatten()
                .any(|content| matches!(content, Content::Plain(text) if text.is_expression()))
            || plot.chart_type.is_expression()
            || plot.data.is_expression()
            || plot.color.is_expression()
            || plot.max_height.as_ref().is_some_and(Prop::is_expression);
        component = component.validate_using(move |component| {
            if needs_key && component.get_key().is_none_or(|key| key.trim().is_empty()) {
                return Err(vec!["a chart needs key() or a fixed heading".to_owned()]);
            }
            if has_expression {
                return Err(vec!["chart settings do not accept expressions".to_owned()]);
            }
            Ok(())
        });

        // Keep the action slot on the frame, outside the read-only refresh target.
        let placeholder = component.lazy_loading_placeholder.take();
        let plot = Arc::new(plot);
        let mut child = CustomComponent::new("chart-plot", {
            let placeholder = placeholder.clone();
            move |context: Context| {
                let plot = Arc::clone(&plot);
                let placeholder = placeholder.clone();
                async move {
                    let context = if nested {
                        context.in_parent_container()
                    } else {
                        context
                    };
                    plot.props(&context, placeholder.as_deref()).await
                }
            }
        });
        if component.lazy_loaded.is_some() || component.polling_interval.is_some() {
            child = child.key("plot");
            child.lazy_loaded = component.lazy_loaded.take();
            child.polling_interval = component.polling_interval.take();
            child.lazy_loading_placeholder = placeholder;
            if nested {
                if let Some(condition) = &mut child.lazy_loaded {
                    in_chart_scope(Arc::make_mut(condition));
                }
                if let Some(interval) = &mut child.polling_interval {
                    in_chart_scope(Arc::make_mut(interval));
                }
                if let Some(placeholder) = &mut child.lazy_loading_placeholder {
                    in_chart_scope(Arc::make_mut(placeholder));
                }
            }
        }

        let frame = Arc::new(frame);
        component
            .schema([child])
            .props(move |context: Context| {
                let frame = Arc::clone(&frame);
                async move { frame.props(&context).await }
            })
            .into()
    }
}

// Plot and empty-state callbacks read the chart's siblings even when the chart nests its children.
fn in_chart_scope<T: Clone + Send + Sync + 'static>(setting: &mut Prop<T>) {
    if setting.is_local() {
        return;
    }
    let original = setting.clone();
    *setting = Prop::from(move |context: Context| {
        let original = original.clone();
        async move { original.resolve(&context.in_parent_container()).await }
    });
}

#[derive(Clone, Debug)]
struct Frame {
    heading: Option<Content>,
    description: Option<Content>,
    collapsible: Prop<bool>,
}

impl Frame {
    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new()
            .prop("collapsible", &self.collapsible, context)
            .await?;
        for (name, text) in [
            ("heading", &self.heading),
            ("description", &self.description),
        ] {
            props = match text {
                Some(Content::Plain(value)) => {
                    props.prop_map(name, value, context, non_empty).await?
                }
                Some(Content::Html(html)) => props.prop(name, html, context).await?,
                None => props.insert(name, Value::Null),
            };
        }
        Ok(props)
    }
}

#[derive(Clone, Debug)]
struct Plot {
    chart_type: Prop<String>,
    data: Prop<Value>,
    color: Prop<Color>,
    max_height: Option<Prop<String>>,
    options: Option<Setting<Value>>,
    assistive_content: Option<Setting<ChartAssistiveContent>>,
    empty: Option<Setting<bool>>,
}

impl Plot {
    async fn props(
        &self,
        context: &Context,
        placeholder: Option<&Prop<Option<HtmlString>>>,
    ) -> laravel::Result<Props> {
        let chart_type = self.chart_type.resolve(context).await?;
        if !matches!(
            chart_type.as_str(),
            "line" | "bar" | "pie" | "doughnut" | "scatter" | "bubble" | "radar" | "polarArea"
        ) {
            return Err(laravel::Error::msg(format!(
                "unsupported chart type [{chart_type}]"
            )));
        }
        let data = self.data.resolve(context).await?;
        let Some(object) = data.as_object() else {
            return Err(laravel::Error::msg("chart data must be a JSON object"));
        };
        let empty = match &self.empty {
            Some(condition) => condition.resolve(context, &data).await?,
            None => object.is_empty(),
        };
        if empty {
            return Ok(
                Props::new().insert("emptyStateHeading", crate::localization::get(EMPTY_HEADING))
            );
        }

        let summary = match &self.assistive_content {
            Some(summary) => Some(summary.resolve(context, &data).await?),
            None => None,
        };
        let options = match &self.options {
            Some(options) => options.resolve(context, &data).await?,
            None => Value::Null,
        };
        if !options.is_null() && !options.is_object() {
            return Err(laravel::Error::msg("chart options must be a JSON object"));
        }
        let max_height = match &self.max_height {
            Some(height) => non_empty(height.resolve(context).await?),
            None => None,
        };
        let mut props = Props::new()
            .insert("chartType", chart_type)
            .insert("chartAssistiveContent", summary)
            .insert("maxHeight", max_height)
            .insert("color", self.color.resolve(context).await?);
        props.values.insert("data".to_owned(), data);
        props.values.insert("options".to_owned(), options);
        if let Some(placeholder) = placeholder
            && let Some(html) = placeholder.resolve(context).await?
        {
            props = props.insert("placeholder", html.as_str());
        }
        Ok(props)
    }
}

/// Text or HTML returned by [`Chart::chart_assistive_content`].
#[derive(Clone, Debug, Serialize)]
#[serde(untagged)]
pub enum ChartAssistiveContent {
    /// Plain text.
    Text(String),
    /// HTML to sanitize in the browser.
    Html(HtmlString),
}

impl From<String> for ChartAssistiveContent {
    fn from(text: String) -> Self {
        Self::Text(text)
    }
}

impl From<&str> for ChartAssistiveContent {
    fn from(text: &str) -> Self {
        Self::Text(text.to_owned())
    }
}

impl From<HtmlString> for ChartAssistiveContent {
    fn from(html: HtmlString) -> Self {
        Self::Html(html)
    }
}

/// A value or a callback receiving the [`Context`] and optionally the chart's data. `Kind` is inferred.
#[derive(Debug)]
pub struct ChartSetting<T, Kind>(Setting<T>, PhantomData<fn() -> Kind>);

impl<T: Clone + Send + 'static, V: Into<T>> From<V> for ChartSetting<T, (V,)> {
    fn from(value: V) -> Self {
        Self(Setting::Standard(Prop::fixed(value.into())), PhantomData)
    }
}

impl<T, F, Fut, V> From<F> for ChartSetting<T, (Fut, V)>
where
    T: Clone + Send + 'static,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<V>> + Send + 'static,
    V: Into<T>,
{
    fn from(callback: F) -> Self {
        Self(
            Setting::Standard(Prop::from(move |context| {
                let result = callback(context);
                async move { result.await.map(Into::into) }
            })),
            PhantomData,
        )
    }
}

impl<T, F, Fut, V> From<F> for ChartSetting<T, (Fut, V, Value)>
where
    F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<V>> + Send + 'static,
    V: Into<T>,
{
    fn from(callback: F) -> Self {
        Self(
            Setting::WithData(Arc::new(move |context, data| {
                let result = callback(context, data);
                Box::pin(async move { result.await.map(Into::into) })
            })),
            PhantomData,
        )
    }
}

#[derive(Clone)]
enum Setting<T> {
    Standard(Prop<T>),
    WithData(Arc<dyn Fn(Context, Value) -> CallbackFuture<T> + Send + Sync>),
}

impl<T: Clone + Send + 'static> Setting<T> {
    async fn resolve(&self, context: &Context, data: &Value) -> laravel::Result<T> {
        match self {
            Self::Standard(prop) => prop.resolve(context).await,
            Self::WithData(callback) => {
                callback(context.with_state(context.state().snapshot()), data.clone()).await
            }
        }
    }
}

impl<T: fmt::Debug> fmt::Debug for Setting<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Standard(prop) => prop.fmt(formatter),
            Self::WithData(_) => formatter.write_str("<callback>"),
        }
    }
}
