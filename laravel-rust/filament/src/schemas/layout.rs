use std::collections::BTreeMap;
use std::future::Future;
use std::marker::PhantomData;
use std::mem;
use std::sync::Arc;

use serde::{Deserialize, Serialize, Serializer};
use serde_json::{Map, Value, json};

use crate::expression::{Expression, Node};
use crate::forms::FormState;
use crate::props::Prop;
use crate::{Alignment, Context};

/// The viewport or container width from which a grid setting applies.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Breakpoint {
    /// All widths, until another breakpoint overrides it.
    Default,
    /// At least 40rem.
    Sm,
    /// At least 48rem.
    Md,
    /// At least 64rem.
    Lg,
    /// At least 80rem.
    Xl,
    /// At least 96rem.
    #[serde(rename = "2xl")]
    TwoXl,
    /// A container at least 16rem wide.
    #[serde(rename = "@3xs")]
    ContainerThreeXs,
    /// A container at least 18rem wide.
    #[serde(rename = "@2xs")]
    ContainerTwoXs,
    /// A container at least 20rem wide.
    #[serde(rename = "@xs")]
    ContainerXs,
    /// A container at least 24rem wide.
    #[serde(rename = "@sm")]
    ContainerSm,
    /// A container at least 28rem wide.
    #[serde(rename = "@md")]
    ContainerMd,
    /// A container at least 32rem wide.
    #[serde(rename = "@lg")]
    ContainerLg,
    /// A container at least 36rem wide.
    #[serde(rename = "@xl")]
    ContainerXl,
    /// A container at least 42rem wide.
    #[serde(rename = "@2xl")]
    ContainerTwoXl,
    /// A container at least 48rem wide.
    #[serde(rename = "@3xl")]
    ContainerThreeXl,
    /// A container at least 56rem wide.
    #[serde(rename = "@4xl")]
    ContainerFourXl,
    /// A container at least 64rem wide.
    #[serde(rename = "@5xl")]
    ContainerFiveXl,
    /// A container at least 72rem wide.
    #[serde(rename = "@6xl")]
    ContainerSixXl,
    /// A container at least 80rem wide.
    #[serde(rename = "@7xl")]
    ContainerSevenXl,
    /// The `Sm` viewport breakpoint without container query support.
    #[serde(rename = "!@sm")]
    FallbackSm,
    /// The `Md` viewport breakpoint without container query support.
    #[serde(rename = "!@md")]
    FallbackMd,
    /// The `Lg` viewport breakpoint without container query support.
    #[serde(rename = "!@lg")]
    FallbackLg,
    /// The `Xl` viewport breakpoint without container query support.
    #[serde(rename = "!@xl")]
    FallbackXl,
    /// The `TwoXl` viewport breakpoint without container query support.
    #[serde(rename = "!@2xl")]
    FallbackTwoXl,
}

impl Breakpoint {
    pub(crate) fn is_viewport(value: &Value) -> bool {
        matches!(
            value.as_str(),
            Some("default" | "sm" | "md" | "lg" | "xl" | "2xl")
        )
    }
}

impl From<Breakpoint> for Prop<Breakpoint> {
    fn from(breakpoint: Breakpoint) -> Self {
        Self::fixed(breakpoint)
    }
}

/// How many columns a component occupies in its parent schema at a breakpoint.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Span {
    /// All the columns in the row.
    Full,
    /// A positive count, capped in the browser at the number of available columns.
    #[serde(untagged)]
    Count(usize),
}

/// A column count or span. Pass a number for [`Breakpoint::Lg`] or an array of
/// `(Breakpoint, value)` pairs. Each value applies until the next declared breakpoint.
#[derive(Clone, Debug)]
pub struct Responsive<T>(Option<Arc<BTreeMap<Breakpoint, T>>>);

impl<T> Responsive<T> {
    fn new<const N: usize>(values: [(Breakpoint, T); N]) -> Self {
        Self(Some(Arc::new(BTreeMap::from(values))))
    }

    pub(crate) fn is_default(&self) -> bool {
        self.0.is_none()
    }

    fn merge(&mut self, values: Self)
    where
        T: Copy,
    {
        if let (Some(current), Some(next)) = (&mut self.0, &values.0) {
            Arc::make_mut(current).extend(next.iter());
        } else {
            *self = values;
        }
    }
}

impl<T> Default for Responsive<T> {
    fn default() -> Self {
        Self(None)
    }
}

impl<T: Serialize> Serialize for Responsive<T> {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        self.0.as_deref().serialize(serializer)
    }
}

impl Responsive<usize> {
    pub(crate) fn remove(&mut self, breakpoint: Breakpoint) {
        if let Some(columns) = &mut self.0 {
            Arc::make_mut(columns).remove(&breakpoint);
            if columns.is_empty() {
                self.0 = None;
            }
        }
    }

    pub(crate) fn max_columns(&self) -> Option<usize> {
        self.0.as_ref()?.values().copied().max()
    }

    pub(crate) fn merge_columns(&mut self, columns: Self) {
        // A standalone grid omits a count of one, but it still overrides `Lg` here.
        self.merge(if columns.is_default() {
            [(Breakpoint::Lg, 1)].into()
        } else {
            columns.checked()
        });
    }

    /// Whether there's a breakpoint and every column count is positive.
    pub(crate) fn is_valid(&self) -> bool {
        self.0
            .as_deref()
            .is_none_or(|counts| !counts.is_empty() && counts.values().all(|count| *count > 0))
    }

    /// The column counts, checked when a setter takes them.
    pub(crate) fn checked(self) -> Self {
        assert!(
            self.0.as_deref().is_none_or(|counts| !counts.is_empty()),
            "a responsive layout needs at least one breakpoint"
        );
        assert!(self.is_valid(), "schema columns must be positive");
        self
    }
}

impl From<usize> for Responsive<usize> {
    fn from(count: usize) -> Self {
        if count == 1 {
            return Self::default();
        }
        [(Breakpoint::Lg, count)].into()
    }
}

impl<T, const N: usize> From<[(Breakpoint, T); N]> for Responsive<T> {
    fn from(values: [(Breakpoint, T); N]) -> Self {
        Self::new(values)
    }
}

impl From<Responsive<usize>> for Prop<Responsive<usize>> {
    fn from(columns: Responsive<usize>) -> Self {
        Self::fixed(columns.checked())
    }
}

impl From<usize> for Prop<Responsive<usize>> {
    fn from(count: usize) -> Self {
        Self::fixed(Responsive::from(count).checked())
    }
}

impl<const N: usize> From<[(Breakpoint, usize); N]> for Prop<Responsive<usize>> {
    fn from(values: [(Breakpoint, usize); N]) -> Self {
        Self::fixed(Responsive::from(values).checked())
    }
}

impl Responsive<Span> {
    #[doc(hidden)]
    pub fn merge_spans(&mut self, spans: Self) {
        if let Some(values) = &spans.0 {
            assert!(
                !values.is_empty(),
                "a responsive layout needs at least one breakpoint"
            );
            assert!(
                values.values().all(|span| *span != Span::Count(0)),
                "column spans must be positive"
            );
        }
        self.merge(spans);
    }
}

impl From<Responsive<usize>> for Prop<Option<Responsive<usize>>> {
    fn from(columns: Responsive<usize>) -> Self {
        Self::fixed(Some(columns.checked()))
    }
}

impl From<usize> for Prop<Option<Responsive<usize>>> {
    fn from(count: usize) -> Self {
        Self::from(Responsive::from(count))
    }
}

impl<const N: usize> From<[(Breakpoint, usize); N]> for Prop<Option<Responsive<usize>>> {
    fn from(values: [(Breakpoint, usize); N]) -> Self {
        Self::from(Responsive::from(values))
    }
}

impl From<usize> for Responsive<Span> {
    fn from(count: usize) -> Self {
        Span::Count(count).into()
    }
}

impl From<Span> for Responsive<Span> {
    fn from(span: Span) -> Self {
        [
            (Breakpoint::Default, Span::Count(1)),
            (Breakpoint::Lg, span),
        ]
        .into()
    }
}

impl From<i32> for Responsive<i32> {
    fn from(order: i32) -> Self {
        [(Breakpoint::Lg, order)].into()
    }
}

trait GridValue: Serialize {
    const ZERO_ERROR: Option<&'static str>;
    const SPAN: bool = false;
}

impl GridValue for usize {
    const ZERO_ERROR: Option<&'static str> = Some("schema columns must be positive");
}

impl GridValue for Span {
    const ZERO_ERROR: Option<&'static str> = Some("column spans must be positive");
    const SPAN: bool = true;
}

impl GridValue for i32 {
    const ZERO_ERROR: Option<&'static str> = None;
}

// A callback and a browser rule accept the same result shapes. Nullable pairs
// reset individual breakpoints, without changing `Responsive` for standalone grids.
trait GridResult<T>: Serialize {}

impl<T: GridValue> GridResult<T> for T {}
impl GridResult<Span> for usize {}
impl<T: GridValue> GridResult<T> for Responsive<T> {}
impl<T: GridValue> GridResult<T> for Responsive<Option<T>> {}
impl<T, const N: usize> GridResult<T> for [(Breakpoint, T); N] where Self: Serialize {}
impl<T, const N: usize> GridResult<T> for [(Breakpoint, Option<T>); N] where Self: Serialize {}

type Values = Map<String, Value>;

// Expression literals have already been serialized by `when` or `switch`. Normalize
// their results only, leaving the condition and case labels untouched.
fn normalize<T: GridValue>(value: Value) -> Result<Values, &'static str> {
    let values = match value {
        Value::Object(values) => values,
        Value::Array(pairs) => serde_json::from_value::<Vec<(String, Value)>>(Value::Array(pairs))
            .map_err(|_| "invalid grid breakpoints")?
            .into_iter()
            .collect(),
        // A standalone `Responsive<usize>` omits a count of one.
        Value::Null => Map::from_iter([("lg".to_owned(), 1.into())]),
        value if T::SPAN => {
            Map::from_iter([("default".to_owned(), 1.into()), ("lg".to_owned(), value)])
        }
        value => Map::from_iter([("lg".to_owned(), value)]),
    };
    if values.is_empty() {
        return Err("a responsive layout needs at least one breakpoint");
    }
    if let Some(error) = T::ZERO_ERROR
        && values.values().any(|value| value == 0)
    {
        return Err(error);
    }
    Ok(values)
}

#[derive(Clone, Debug)]
enum Declaration {
    Fixed(Values),
    Callback(Option<String>, Prop<Values>),
    Expression(Node),
}

impl Declaration {
    fn replaces(&self, key: &str) -> bool {
        match self {
            Self::Fixed(values) => values.contains_key(key),
            Self::Callback(Some(breakpoint), _) => breakpoint == key,
            _ => false,
        }
    }
}

fn breakpoint_key(breakpoint: Breakpoint) -> String {
    json!(breakpoint)
        .as_str()
        .expect("a breakpoint is text")
        .to_owned()
}

/// A grid count, span, start or order. Pass a scalar, breakpoint pairs, a callback
/// returning either, or a browser expression with those results.
#[derive(Clone, Debug)]
pub struct GridSetting<T>(Option<Arc<Vec<Declaration>>>, PhantomData<fn() -> T>);

impl<T> GridSetting<T> {
    fn new(value: Declaration) -> Self {
        Self(Some(Arc::new(vec![value])), PhantomData)
    }

    /// Clears an earlier declaration at one breakpoint, including an expression result.
    #[must_use]
    pub fn without(breakpoint: Breakpoint) -> Self {
        Self::new(Declaration::Fixed(Map::from_iter([(
            breakpoint_key(breakpoint),
            Value::Null,
        )])))
    }

    pub(crate) fn merge(&mut self, next: Self) {
        let Some(current) = &mut self.0 else {
            *self = next;
            return;
        };
        let Some(next) = next.0 else { return };
        let current = Arc::make_mut(current);
        for declaration in Arc::unwrap_or_clone(next) {
            // Replacements must follow intervening callbacks and browser rules.
            current.retain_mut(|part| match part {
                Declaration::Fixed(previous) => {
                    previous.retain(|key, _| !declaration.replaces(key));
                    !previous.is_empty()
                }
                Declaration::Callback(Some(key), _) => !declaration.replaces(key),
                _ => true,
            });
            current.push(declaration);
        }
    }

    pub(crate) fn is_local(&self) -> bool {
        self.0.as_ref().is_none_or(|parts| {
            !parts
                .iter()
                .any(|part| matches!(part, Declaration::Callback(..)))
        })
    }

    pub(crate) async fn resolve(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Option<Value>> {
        let Some(declarations) = &self.0 else {
            return Ok(None);
        };
        let mut parts = Vec::new();
        let mut map = Map::new();
        for declaration in declarations.iter() {
            match declaration {
                Declaration::Fixed(values) => map.extend(values.clone()),
                Declaration::Callback(_, callback) => {
                    map.extend(callback.resolve_in(context, state).await?)
                }
                Declaration::Expression(node) => {
                    if !map.is_empty() {
                        parts.push(part(mem::take(&mut map)));
                    }
                    parts.push(node.absolute(context.container_levels()).to_json());
                }
            }
        }
        if parts.is_empty() {
            map.retain(|_, value| !value.is_null());
            return Ok((!map.is_empty()).then_some(Value::Object(map)));
        }
        if !map.is_empty() {
            parts.push(part(map));
        }
        Ok(Some(Value::Array(parts)))
    }
}

impl<T> Default for GridSetting<T> {
    fn default() -> Self {
        Self(None, PhantomData)
    }
}

impl<T: GridValue> From<Responsive<T>> for GridSetting<T> {
    fn from(values: Responsive<T>) -> Self {
        let map = normalize::<T>(json!(values)).unwrap_or_else(|error| panic!("{error}"));
        Self::new(Declaration::Fixed(map))
    }
}

impl<T: GridValue, const N: usize> From<[(Breakpoint, T); N]> for GridSetting<T> {
    fn from(values: [(Breakpoint, T); N]) -> Self {
        Responsive::from(values).into()
    }
}

impl From<usize> for GridSetting<usize> {
    fn from(value: usize) -> Self {
        [(Breakpoint::Lg, value)].into()
    }
}

impl From<i32> for GridSetting<i32> {
    fn from(value: i32) -> Self {
        [(Breakpoint::Lg, value)].into()
    }
}

impl From<Span> for GridSetting<Span> {
    fn from(value: Span) -> Self {
        Responsive::from(value).into()
    }
}

impl From<usize> for GridSetting<Span> {
    fn from(value: usize) -> Self {
        Span::Count(value).into()
    }
}

impl<T, F, Fut, R> From<F> for GridSetting<T>
where
    T: GridValue,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    R: GridResult<T>,
{
    fn from(callback: F) -> Self {
        Self::new(Declaration::Callback(
            None,
            Prop::from(move |context| {
                let result = callback(context);
                async move { normalize::<T>(json!(result.await?)).map_err(laravel::Error::msg) }
            }),
        ))
    }
}

impl<T, F, Fut, R> From<(Breakpoint, F)> for GridSetting<T>
where
    T: GridValue,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    R: Into<Option<T>>,
{
    fn from((breakpoint, callback): (Breakpoint, F)) -> Self {
        let key = breakpoint_key(breakpoint);
        Self::new(Declaration::Callback(
            Some(key.clone()),
            Prop::from(move |context| {
                let result = callback(context);
                let key = key.clone();
                async move {
                    let value: Option<T> = result.await?.into();
                    normalize::<T>(Value::Object(Map::from_iter([(key, json!(value))])))
                        .map_err(laravel::Error::msg)
                }
            }),
        ))
    }
}

impl<T: GridValue, R: GridResult<T>> From<Expression<R>> for GridSetting<T> {
    fn from(expression: Expression<R>) -> Self {
        let mut node = expression.node;
        let normalize_result = |result: &mut Node| {
            let Node::Value(value) = result else {
                unreachable!("grid results are literals")
            };
            *value = Value::Object(
                normalize::<T>(value.take()).unwrap_or_else(|error| panic!("{error}")),
            );
        };
        match &mut node {
            Node::If(_, then, otherwise) => {
                normalize_result(then);
                normalize_result(otherwise);
            }
            Node::Switch {
                cases, otherwise, ..
            } => {
                for (_, result) in cases {
                    normalize_result(result);
                }
                normalize_result(otherwise);
            }
            _ => panic!("a grid expression must return responsive values"),
        }
        Self::new(Declaration::Expression(node))
    }
}

fn part(map: Values) -> Value {
    if map.values().any(Value::is_null) {
        json!({"value": map})
    } else {
        Value::Object(map)
    }
}

/// A layout flag: a boolean or a server callback. For spacing, returning `None`
/// defers to the setting on the component's schema.
#[derive(Clone, Debug)]
pub struct LayoutFlag(Arc<Prop<Option<bool>>>);

impl From<bool> for LayoutFlag {
    fn from(value: bool) -> Self {
        Self(Arc::new(Prop::fixed(Some(value))))
    }
}

impl<F, Fut, R> From<F> for LayoutFlag
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    R: Into<Option<bool>>,
{
    fn from(callback: F) -> Self {
        Self(Arc::new(Prop::from(move |context| {
            let result = callback(context);
            async move { result.await.map(Into::into) }
        })))
    }
}

async fn flag(
    component: Option<&LayoutFlag>,
    schema: Option<&LayoutFlag>,
    context: &Context,
    state: &FormState,
) -> laravel::Result<Option<bool>> {
    for flag in [component, schema].into_iter().flatten() {
        if let Some(value) = flag.0.resolve_in(context, state).await? {
            return Ok(Some(value));
        }
    }
    Ok(None)
}

/// A schema's settings or its owner's overrides, retained until rendering so callbacks
/// can see the filled state of later fields.
#[derive(Clone, Debug, Default)]
pub(crate) struct Layout {
    pub(super) alignment: Option<Alignment>,
    pub(super) root_heading_level: Option<i32>,
    pub(super) default_columns: Option<usize>,
    pub(crate) columns: GridSetting<usize>,
    pub(crate) gap: Option<LayoutFlag>,
    pub(crate) dense: Option<LayoutFlag>,
}

impl Layout {
    pub(super) fn is_default(&self) -> bool {
        self.alignment.is_none()
            && self.root_heading_level.is_none()
            && self.columns.0.is_none()
            && self
                .gap
                .as_ref()
                .is_none_or(|gap| gap.0.value() == Some(&Some(true)))
            && self
                .dense
                .as_ref()
                .is_none_or(|dense| dense.0.value() == Some(&Some(false)))
    }

    pub(crate) fn is_local(&self) -> bool {
        self.is_local_with_overrides(&Self::default())
    }

    pub(crate) fn is_local_with_overrides(&self, owner: &Self) -> bool {
        let gap = owner.gap.as_ref().or(self.gap.as_ref());
        let dense = owner.dense.as_ref().or(self.dense.as_ref());
        self.effective_columns(owner).is_local()
            && gap.is_none_or(|flag| flag.0.is_local())
            && (gap.is_some_and(|flag| flag.0.value() == Some(&Some(false)))
                || dense.is_none_or(|flag| flag.0.is_local()))
    }

    fn effective_columns<'a>(&'a self, owner: &'a Self) -> &'a GridSetting<usize> {
        if owner.columns.0.is_some() {
            &owner.columns
        } else {
            &self.columns
        }
    }

    // A block can supply the schema for either an item or an editor. Keep its overrides
    // on that schema without running callbacks until the receiving form has been filled.
    pub(crate) fn apply_overrides(&mut self, owner: &Self) {
        self.columns = self.effective_columns(owner).clone();
        for (setting, replacement) in [(&mut self.gap, &owner.gap), (&mut self.dense, &owner.dense)]
        {
            let Some(replacement) = replacement else {
                continue;
            };
            *setting = Some(match setting.take() {
                Some(fallback) if replacement.0.value().is_none() => {
                    let replacement = replacement.clone();
                    LayoutFlag::from(move |context: Context| {
                        let replacement = replacement.clone();
                        let fallback = fallback.clone();
                        async move {
                            flag(
                                Some(&replacement),
                                Some(&fallback),
                                &context,
                                context.state(),
                            )
                            .await
                        }
                    })
                }
                _ => replacement.clone(),
            });
        }
    }

    pub(crate) async fn resolve(&self, context: &Context) -> laravel::Result<SchemaLayout> {
        self.with_overrides(&Self::default(), context, context.state())
            .await
    }

    pub(crate) async fn with_overrides(
        &self,
        owner: &Self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<SchemaLayout> {
        let columns = self.effective_columns(owner);
        let columns = if columns.0.is_some() {
            columns.resolve(context, state).await?
        } else {
            owner.default_columns.map(|count| json!({"lg": count}))
        };
        let gap =
            if flag(owner.gap.as_ref(), self.gap.as_ref(), context, state).await? == Some(false) {
                Some("none")
            } else if flag(owner.dense.as_ref(), self.dense.as_ref(), context, state).await?
                == Some(true)
            {
                Some("compact")
            } else {
                None
            };
        Ok(SchemaLayout {
            columns,
            gap,
            alignment: self.alignment,
            root_heading_level: self.root_heading_level,
        })
    }
}

#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct SchemaLayout {
    #[serde(skip_serializing_if = "Option::is_none")]
    alignment: Option<Alignment>,
    #[serde(skip_serializing_if = "Option::is_none")]
    root_heading_level: Option<i32>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(super) columns: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    gap: Option<&'static str>,
}

impl SchemaLayout {
    pub(crate) fn is_default(&self) -> bool {
        self.alignment.is_none()
            && self.root_heading_level.is_none()
            && self.columns.is_none()
            && self.gap.is_none()
    }
}

/// Placement in the surrounding grid, independent of the component's own child layout.
#[derive(Clone, Debug, Default)]
pub struct GridPlacement {
    pub(super) span: GridSetting<Span>,
    start: GridSetting<usize>,
    order: GridSetting<i32>,
    container: Option<LayoutFlag>,
}

impl GridPlacement {
    #[doc(hidden)]
    pub fn span(&mut self, value: GridSetting<Span>) {
        self.span.merge(value);
    }

    #[doc(hidden)]
    pub fn start(&mut self, value: GridSetting<usize>) {
        self.start.merge(value);
    }

    #[doc(hidden)]
    pub fn order(&mut self, value: GridSetting<i32>) {
        self.order.merge(value);
    }

    #[doc(hidden)]
    pub fn container(&mut self, value: LayoutFlag) {
        self.container = Some(value);
    }

    pub(crate) fn is_local(&self) -> bool {
        self.span.is_local()
            && self.start.is_local()
            && self.order.is_local()
            && self.container.as_ref().is_none_or(|flag| flag.0.is_local())
    }

    pub(crate) async fn resolve(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<GridProps> {
        Ok(GridProps {
            column_span: self.span.resolve(context, state).await?,
            column_start: self.start.resolve(context, state).await?,
            column_order: self.order.resolve(context, state).await?,
            grid_container: flag(self.container.as_ref(), None, context, state)
                .await?
                .unwrap_or(false),
        })
    }
}

#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct GridProps {
    #[serde(skip_serializing_if = "Option::is_none")]
    column_span: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    column_start: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    column_order: Option<Value>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    grid_container: bool,
}

impl GridProps {
    pub(crate) fn is_default(&self) -> bool {
        self.column_span.is_none()
            && self.column_start.is_none()
            && self.column_order.is_none()
            && !self.grid_container
    }
}
