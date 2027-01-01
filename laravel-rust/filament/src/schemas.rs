//! Schemas: trees of components that make up a page's content.

mod badge;
mod button;
mod callout;
mod center;
mod chart;
#[cfg(feature = "database")]
mod collaboration_center;
pub(crate) mod display_items;
mod dropdown;
mod dropdown_item;
mod empty_state;
mod fieldset;
pub(crate) mod flex;
mod grid;
mod group;
mod hint;
mod icon;
mod icon_button;
mod image;
mod inbox;
mod inbox_item;
mod layout;
mod link;
mod modal;
#[cfg(feature = "database")]
pub(crate) mod presence;
mod section;
mod simple_header;
mod stat;
mod surface;
mod tab;
mod table_column;
mod tabs;
mod text;
mod timeline;
mod trigger;
mod unordered_list;
mod wizard;

use std::collections::{BTreeMap, BTreeSet};
use std::error::Error;
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;
#[cfg(feature = "database")]
use std::sync::Weak;
use std::time::Duration;

use laravel::str::Str;
use laravel::validation::{InvalidInput, Rules};
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use crate::actions::ParentForm;
#[cfg(feature = "database")]
use crate::actions::{Action, ActionHost};
use crate::forms::{AfterStateUpdated, CallbackFuture, Field, Form, FormState};
use crate::infolists::EntryScope;
use crate::props::{IntoProps, Prop, Props};
#[cfg(feature = "database")]
use crate::realtime::ListSubscription;
use crate::tables::{ActionTable, FilterTrigger, RecordActionSchema};
use crate::tree::lock;
use crate::{Alignment, Context, HtmlString, Subject, Upload};

pub use badge::Badge;
pub use button::Button;
pub use callout::Callout;
pub use center::Center;
pub(crate) use chart::ChartFilterState;
pub use chart::{Chart, ChartAssistiveContent, ChartSetting};
#[cfg(feature = "database")]
pub use collaboration_center::CollaborationCenter;
pub use display_items::{DisplayItem, DisplayItems};
pub use dropdown::{Dropdown, DropdownConfiguration, DropdownPlacement};
pub use dropdown_item::DropdownItem;
pub(crate) use empty_state::EmptyStateSource;
pub use empty_state::{EmptyState, EmptyStateContent};
pub use fieldset::Fieldset;
pub use flex::Flex;
pub use grid::Grid;
pub use group::Group;
#[doc(hidden)]
pub use hint::Hint;
pub use hint::IntoHintAction;
pub(crate) use hint::actions_slot;
pub use icon::Icon;
pub use icon_button::IconButton;
pub use image::{Image, ImageDimension};
pub use inbox::Inbox;
pub use inbox_item::InboxItem;
#[doc(hidden)]
pub use layout::GridPlacement;
pub use layout::{Breakpoint, GridSetting, LayoutFlag, Responsive, Span};
pub(crate) use layout::{Layout, SchemaLayout};
pub use link::Link;
pub(crate) use modal::DefaultAction;
pub use modal::{FooterAction, Modal, ModalConfiguration};
#[cfg(feature = "database")]
pub use presence::Presence;
pub use section::{HeadingLevel, Section};
pub use simple_header::SimpleHeader;
pub use stat::{Stat, StatChart, StatValue};
pub(crate) use surface::{Dispatch, Surface, Surfaces};
pub use tab::{Tab, TabBadgeSetting};
pub use table_column::{TableColumn, TableColumnWidth};
pub use tabs::Tabs;
pub(crate) use text::Content as TextSetting;
pub use text::{Text, TextContent};
pub use timeline::{Timeline, TimelineEntry, TimelinePage, TimelineSource};
#[doc(hidden)]
pub use trigger::TriggerChange;
pub(crate) use trigger::Triggers;
pub use trigger::{Trigger, TriggerConfiguration};
pub use unordered_list::UnorderedList;
pub use wizard::{Step, Wizard, WizardActionCustomizer, WizardSteps};

// Optional settings must preserve explicit false values without sending defaults.
macro_rules! optional_settings {
    // Settings several owners share, each holding them in its `$holder` field.
    ([$($owner:ident),+].$holder:ident, $settings:ident, $($fields:tt)+) => {
        crate::schemas::optional_settings!(@settings $settings, $($fields)+);
        crate::schemas::optional_settings!(@owners [$($owner),+] $holder, $($fields)+);
    };
    (@owners [$owner:ident $(, $rest:ident)*] $holder:ident, $($fields:tt)+) => {
        crate::schemas::optional_settings!(@setters $owner.$holder, $($fields)+);
        crate::schemas::optional_settings!(@owners [$($rest),*] $holder, $($fields)+);
    };
    (@owners [] $holder:ident, $($fields:tt)+) => {};
    (@setters $owner:ident.$holder:ident, $($(#[$documentation:meta])* $field:ident: $kind:ty => $name:literal),+ $(,)?) => {
        impl $owner {
            $($(#[$documentation])*
            #[must_use]
            pub fn $field(mut self, value: impl Into<Prop<$kind>>) -> Self {
                self.$holder.$field = Some(value.into());
                self
            })+
        }
    };
    ($owner:ident, $settings:ident, $($fields:tt)+) => {
        crate::schemas::optional_settings!(@settings $settings, $($fields)+);
        crate::schemas::optional_settings!(@setters $owner.settings, $($fields)+);
    };
    (@settings $settings:ident, $($(#[$documentation:meta])* $field:ident: $kind:ty => $name:literal),+ $(,)?) => {
        #[derive(Clone, Debug, Default)]
        struct $settings {
            $($field: Option<Prop<$kind>>,)+
        }

        impl $settings {
            async fn render(&self, mut props: Props, context: &Context) -> laravel::Result<Props> {
                $(if let Some(value) = &self.$field {
                    props = props.prop_map($name, value, context, |value| {
                        let value = serde_json::to_value(value).unwrap_or(serde_json::Value::Null);
                        // A blank icon is no icon, as Classic renders nothing for it.
                        if $name == "icon" && value.as_str() == Some("") {
                            serde_json::Value::Null
                        } else {
                            value
                        }
                    }).await?;
                })+
                Ok(props)
            }
        }
    };
}
pub(crate) use optional_settings;

#[derive(Debug)]
pub(crate) struct SchemaInputs {
    pub(crate) names: BTreeSet<String>,
    pub(crate) rules: Rules,
}

/// A reusable collection of components and its presentation, without a key or state scope.
#[derive(Clone, Debug)]
pub struct Schema {
    pub(crate) name: Option<Arc<str>>,
    pub(crate) inputs: Option<Arc<SchemaInputs>>,
    pub(crate) components: Arc<Vec<Component>>,
    pub(crate) layout: Layout,
    #[cfg(feature = "database")]
    pub(crate) action_host: Option<ActionHost>,
    pub(crate) subject: Option<Subject>,
    pub(crate) lazy_loaded: Option<Arc<Prop<bool>>>,
    pub(crate) loading_placeholder: Option<Arc<Prop<Option<HtmlString>>>>,
    /// An isolated editor validates browser values but leaves conversion and storage to the owner.
    pub(crate) edits_draft: bool,
    pub(crate) uses_page_keys: bool,
    from_state: Option<bool>,
    inline_label: Option<bool>,
}

impl Schema {
    /// Creates a one-column schema from an array, a vector or a tuple of up to 16 items.
    /// Strings and [`HtmlString`] values become [`Text`] components.
    #[must_use]
    pub fn new(components: impl Into<Self>) -> Self {
        components.into()
    }

    /// Aligns the content to the start of the line.
    #[must_use]
    pub fn start<Kind>(components: impl Into<SchemaContent<Kind>>) -> Self {
        Self::aligned(components, Alignment::Start)
    }

    /// Centers the content on the line.
    #[must_use]
    pub fn center<Kind>(components: impl Into<SchemaContent<Kind>>) -> Self {
        Self::aligned(components, Alignment::Center)
    }

    /// Aligns the content to the end of the line.
    #[must_use]
    pub fn end<Kind>(components: impl Into<SchemaContent<Kind>>) -> Self {
        Self::aligned(components, Alignment::End)
    }

    /// Distributes the content across the line with space between components.
    #[must_use]
    pub fn between<Kind>(components: impl Into<SchemaContent<Kind>>) -> Self {
        Self::aligned(components, Alignment::Between)
    }

    fn aligned<Kind>(components: impl Into<SchemaContent<Kind>>, alignment: Alignment) -> Self {
        let mut schema = components.into().0;
        schema.layout.alignment = Some(alignment);
        schema
    }

    fn from_components(components: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        Self {
            name: None,
            inputs: None,
            components: Arc::new(components.into_iter().map(Into::into).collect()),
            layout: Layout::default(),
            #[cfg(feature = "database")]
            action_host: None,
            subject: None,
            lazy_loaded: None,
            loading_placeholder: None,
            edits_draft: false,
            uses_page_keys: false,
            from_state: None,
            inline_label: None,
        }
    }

    /// Defers rendering a keyed owner's child schema without deferring form state or validation.
    #[must_use]
    pub fn lazy_loaded(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.lazy_loaded = (condition.value() != Some(&false)).then(|| Arc::new(condition));
        self
    }

    /// Shows decorative HTML while loading. A callback may return `None` for the default indicator.
    #[must_use]
    pub fn loading_placeholder(mut self, placeholder: impl Into<Prop<Option<HtmlString>>>) -> Self {
        self.loading_placeholder = Some(Arc::new(placeholder.into()));
        self
    }

    /// Restores the default loading indicator.
    #[must_use]
    pub fn without_loading_placeholder(mut self) -> Self {
        self.loading_placeholder = None;
        self
    }

    /// Updates column counts with a number for [`Breakpoint::Lg`] or an array of
    /// `(Breakpoint, usize)` pairs. Before the first breakpoint the schema has one column.
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<GridSetting<usize>>) -> Self {
        self.layout.columns.merge(columns.into());
        self
    }

    /// Starts headings in this schema at `level` (at least one). Above six they render as paragraphs.
    #[must_use]
    pub fn root_heading_level(mut self, level: i32) -> Self {
        self.layout.root_heading_level = Some(level.max(1));
        self
    }

    crate::component_builders!(@spacing self, self.layout);

    /// Binds a subject for the components in this schema. Entries read a JSON subject by
    /// name, starting here, unless this schema explicitly enables [`Self::from_state`].
    #[must_use]
    pub fn subject(mut self, subject: impl Into<Subject>) -> Self {
        self.subject = Some(subject.into());
        self
    }

    /// Clears the inherited subject for the components in this schema.
    #[must_use]
    pub fn without_subject(mut self) -> Self {
        self.subject = Some(Subject::none());
        self
    }

    /// Reads entries from the form's browser-visible fields, or from the subject when
    /// `false`. Neither choice changes the subject.
    /// Direct reads with a fixed default send that default to the browser, even when unused.
    #[must_use]
    pub fn from_state(mut self, enabled: bool) -> Self {
        self.from_state = Some(enabled);
        self
    }

    /// Sets whether entries show their label beside the value unless they override it.
    #[must_use]
    pub fn inline_label(mut self, inline: bool) -> Self {
        self.inline_label = Some(inline);
        self
    }

    pub(crate) fn entry_scope(&self, parent: &EntryScope) -> EntryScope {
        EntryScope {
            from_state: self
                .from_state
                .unwrap_or(self.subject.is_none() && parent.from_state),
            subject_path: if self.subject.is_some() {
                None
            } else {
                parent.subject_path.clone()
            },
            inline_label: self.inline_label.unwrap_or(parent.inline_label),
            display_only: parent.display_only,
            record_actions: parent.record_actions,
            #[cfg(feature = "database")]
            action_host: self
                .action_host
                .as_ref()
                .or(parent.action_host.as_ref())
                .cloned(),
            read_only_table: parent.read_only_table,
            #[cfg(feature = "database")]
            table_uses_link_keys: parent.table_uses_link_keys,
            local_items: parent.local_items.clone(),
        }
    }
}

impl Default for Schema {
    fn default() -> Self {
        Self::from_components(Vec::<Component>::new())
    }
}

impl<ComponentType: Into<Component>> From<Vec<ComponentType>> for Schema {
    fn from(components: Vec<ComponentType>) -> Self {
        Self::from_components(components)
    }
}

impl<ComponentType: Into<Component>, const N: usize> From<[ComponentType; N]> for Schema {
    fn from(components: [ComponentType; N]) -> Self {
        Self::from_components(components)
    }
}

macro_rules! schema_from_tuple {
    ($($component:ident $index:tt),+) => {
        impl<$($component: Into<Component>),+> From<($($component,)+)> for Schema {
            fn from(components: ($($component,)+)) -> Self {
                Self::from_components([$(components.$index.into()),+] as [Component; _])
            }
        }
    };
}

schema_from_tuple!(A 0);
schema_from_tuple!(A 0, B 1);
schema_from_tuple!(A 0, B 1, C 2);
schema_from_tuple!(A 0, B 1, C 2, D 3);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11, M 12);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11, M 12, N 13);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11, M 12, N 13, O 14);
schema_from_tuple!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11, M 12, N 13, O 14, P 15);

/// Fixed slot content: text, a component, a list of either, or a schema. `Kind` is inferred.
#[derive(Debug)]
pub struct SchemaContent<Kind>(pub(crate) Schema, PhantomData<fn() -> Kind>);

impl<Components: Into<Schema>> From<Components> for SchemaContent<()> {
    fn from(components: Components) -> Self {
        Self(components.into(), PhantomData)
    }
}

impl<C: Into<Component>> From<C> for SchemaContent<Component> {
    fn from(component: C) -> Self {
        Self(Schema::new([component]), PhantomData)
    }
}

/// A fixed schema or a server callback accepted by component `schema()` builders.
/// `Kind` is inferred; browser expressions aren't accepted.
#[derive(Clone, Debug)]
pub struct ComponentSchema<Kind>(pub(crate) Prop<Schema>, PhantomData<fn() -> Kind>);

impl<Components: Into<Schema>> From<Components> for ComponentSchema<()> {
    fn from(components: Components) -> Self {
        Self(Prop::fixed(components.into()), PhantomData)
    }
}

impl<Callback, CallbackFuture, Components> From<Callback>
    for ComponentSchema<(CallbackFuture, Components)>
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Components>> + Send + 'static,
    Components: Into<Schema>,
{
    fn from(callback: Callback) -> Self {
        Self(
            Prop::from(move |context| {
                let future = callback(context);
                async move { future.await.map(Into::into) }
            }),
            PhantomData,
        )
    }
}

/// Adds the builders that every component shares, which
/// [`CustomComponent`](crate::schemas::CustomComponent) has, to `$type`: `key()`, `state_path()`,
/// `lazy_loaded()`, `lazy_loading_placeholder()`, `without_lazy_loading_placeholder()`,
/// `realtime()`, `poll()`, `without_polling()`, `subject_key()`, `without_subject_key()`,
/// `realtime_list()` and `without_realtime_list()` with the `database` feature, `column_span()`,
/// `column_span_full()`, `column_start()`, `column_order()`, `grid_container()`, `schema()`, `columns()`, `gap()`, `without_gap()`, `dense()`, `without_dense()`, `after_state_updated()`,
/// `id()`, `without_id()`, `extra_attributes()`, `merge_extra_attributes()`, `hidden()`, `visible()` and `disabled()`. `$type` keeps them in a `component` field holding a `CustomComponent`, and sets
/// its props with [`CustomComponent::props`](crate::schemas::CustomComponent::props) when it
/// converts into a [`Component`](crate::schemas::Component). They're inherent methods, so apps
/// call them without importing a trait. Filament's [`Section`](crate::schemas::Section) and
/// [`Text`](crate::schemas::Text) use it, and so do custom components:
///
/// ```no_run
/// use filament::props::{Prop, Props};
/// use filament::schemas::{Component, CustomComponent};
/// use filament::{Context, component_builders};
///
/// #[derive(Clone, Debug)]
/// pub struct Callout {
///     component: CustomComponent,
///     tone: Prop<String>,
/// }
///
/// impl Callout {
///     pub fn new() -> Self {
///         Self {
///             component: CustomComponent::new("callout", ()),
///             tone: Prop::fixed("info".to_owned()),
///         }
///     }
///
///     /// Sets the tone: text, a closure, or an [`Expression`](filament::expression::Expression) that the browser
///     /// follows.
///     pub fn tone(mut self, tone: impl Into<Prop<String>>) -> Self {
///         self.tone = tone.into();
///         self
///     }
/// }
///
/// impl From<Callout> for Component {
///     fn from(callout: Callout) -> Self {
///         let tone = callout.tone;
///
///         callout
///             .component
///             .props(move |context: Context| {
///                 let tone = tone.clone();
///
///                 async move {
///                     Props::new()
///                         .prop("tone", &tone, &context)
///                         .await
///                 }
///             })
///             .into()
///     }
/// }
///
/// component_builders!(Callout);
/// ```
#[macro_export]
macro_rules! component_builders {
    (@lazy [$($generics:tt)*] $type:ty) => {
        impl<$($generics)*> $type {
            /// Defers this keyed, read-only component until it enters the viewport.
            #[must_use]
            pub fn lazy_loaded(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.lazy_loaded(condition);
                self
            }

            /// Shows decorative HTML while loading this component.
            #[must_use]
            pub fn lazy_loading_placeholder(mut self, placeholder: impl Into<$crate::props::Prop<Option<$crate::HtmlString>>>) -> Self {
                self.component = self.component.lazy_loading_placeholder(placeholder);
                self
            }

            /// Restores the default loading indicator.
            #[must_use]
            pub fn without_lazy_loading_placeholder(mut self) -> Self {
                self.component = self.component.without_lazy_loading_placeholder();
                self
            }
        }
    };
    ($type:ty) => {
        $crate::__persistence_component_builders!($type);
        $crate::component_builders!(@display $type);
        $crate::component_builders!(@lazy [] $type);
        $crate::component_builders!(@updates [] $type);
        $crate::component_builders!(@state $type);
    };
    (@updates [$($generics:tt)*] $type:ty) => {
        impl<$($generics)*> $type {
            /// Refreshes this keyed, read-only page component when its subject changes.
            #[must_use]
            pub fn realtime(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.realtime(condition);
                self
            }

            /// Refreshes this keyed, read-only component at an interval, including inside forms.
            /// A server callback returns `Some(duration)` to poll or `None` to stop.
            #[must_use]
            pub fn poll(
                mut self,
                interval: impl Into<$crate::props::Prop<Option<std::time::Duration>>>,
            ) -> Self {
                self.component = self.component.poll(interval);
                self
            }

            /// Removes the polling interval, including a previously configured callback.
            #[must_use]
            pub fn without_polling(mut self) -> Self {
                self.component = self.component.without_polling();
                self
            }

            /// Identifies the subject for real-time updates instead of using a model's identity.
            #[must_use]
            pub fn subject_key(mut self, key: impl Into<$crate::props::Prop<String>>) -> Self {
                self.component = self.component.subject_key(key);
                self
            }

            /// Restores automatic model identification for real-time updates.
            #[must_use]
            pub fn without_subject_key(mut self) -> Self {
                self.component = self.component.without_subject_key();
                self
            }
        }

        $crate::__realtime_list_builders!([$($generics)*] $type);
    };
    (@state $type:ty) => {
        impl $type {
            /// Nests fields and entries inside the component under `path`, as
            /// [`CustomComponent::state_path`]($crate::schemas::CustomComponent::state_path) does.
            #[must_use]
            pub fn state_path(mut self, path: impl Into<String>) -> Self {
                self.component = self.component.state_path(path);
                self
            }

            /// Runs `hook` after a field inside the component changes, as
            /// [`CustomComponent::after_state_updated`]($crate::schemas::CustomComponent::after_state_updated)
            /// does.
            #[must_use]
            pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<()>>
                    + Send
                    + 'static,
            {
                self.component = self.component.after_state_updated(hook);
                self
            }

            /// Removes all hooks added to this component with `after_state_updated()`.
            #[must_use]
            pub fn clear_after_state_updated_hooks(mut self) -> Self {
                self.component = self.component.clear_after_state_updated_hooks();
                self
            }

            /// Sets whether every field inside the component is disabled, as
            /// [`CustomComponent::disabled`]($crate::schemas::CustomComponent::disabled) takes it.
            #[must_use]
            pub fn disabled(mut self, disabled: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.disabled(disabled);
                self
            }
        }
    };
    (@scope [$($generics:tt)*] $type:ty) => {
        impl<$($generics)*> $type {
            /// Sets the outer element's HTML ID, as [`CustomComponent::id`]($crate::schemas::CustomComponent::id) does.
            #[must_use]
            pub fn id(mut self, id: impl Into<$crate::props::Prop<String>>) -> Self {
                self.component = self.component.id(id);
                self
            }

            /// Clears the HTML ID set by `id()`.
            #[must_use]
            pub fn without_id(mut self) -> Self {
                self.component = self.component.without_id();
                self
            }

            /// Replaces a named modal owned by this component.
            #[must_use]
            pub fn surface(mut self, name: impl Into<String>, modal: $crate::schemas::Modal) -> Self {
                self.component = self.component.surface(name, modal);
                self
            }

            /// Removes a named modal owned by this component.
            #[must_use]
            pub fn without_surface(mut self, name: impl Into<String>) -> Self {
                self.component = self.component.without_surface(name);
                self
            }

            /// Replaces the inherited subject for this component and its children.
            #[must_use]
            pub fn subject(mut self, subject: impl Into<$crate::Subject>) -> Self {
                self.component = self.component.subject(subject);
                self
            }

            /// Clears the inherited subject for this component and its children.
            #[must_use]
            pub fn without_subject(mut self) -> Self {
                self.component = self.component.without_subject();
                self
            }
        }
    };
    (@leaf [$($generics:tt)*] $type:ty) => {
        $crate::component_builders!(@scope [$($generics)*] $type);
        $crate::component_builders!(@attributes [$($generics)*] $type);
        impl<$($generics)*> $type {
            /// Sets the key that addresses the component on its page and nests the keys of the
            /// components inside it, as [`CustomComponent::key`]($crate::schemas::CustomComponent::key)
            /// does.
            #[must_use]
            pub fn key(mut self, key: impl Into<String>) -> Self {
                self.component = self.component.key(key);
                self
            }

            $crate::component_builders!(@placement);
        }
    };
    (@placement) => {
        /// Updates the span in the surrounding grid.
        #[must_use]
        pub fn column_span(mut self, span: impl Into<$crate::schemas::GridSetting<$crate::schemas::Span>>) -> Self {
            self.component = self.component.column_span(span);
            self
        }

        /// Spans the whole row by default, retaining larger breakpoints.
        #[must_use]
        pub fn column_span_full(mut self) -> Self {
            self.component = self.component.column_span_full();
            self
        }

        /// Sets the starting column in the surrounding grid.
        #[must_use]
        pub fn column_start(mut self, start: impl Into<$crate::schemas::GridSetting<usize>>) -> Self {
            self.component = self.component.column_start(start);
            self
        }

        /// Sets visual order without changing keyboard or reading order.
        #[must_use]
        pub fn column_order(mut self, order: impl Into<$crate::schemas::GridSetting<i32>>) -> Self {
            self.component = self.component.column_order(order);
            self
        }

        /// Uses this component's width for its descendants' container queries.
        #[must_use]
        pub fn grid_container(mut self, condition: impl Into<$crate::schemas::LayoutFlag>) -> Self {
            self.component = self.component.grid_container(condition);
            self
        }
    };
    (@grid $this:ident, $placement:expr) => {
        /// Updates the span in the surrounding grid with a count, breakpoint pairs, callback or expression.
        #[must_use]
        pub fn column_span(mut $this, span: impl Into<$crate::schemas::GridSetting<$crate::schemas::Span>>) -> Self {
            $placement.span(span.into());
            $this
        }

        /// Spans the whole row by default, retaining larger breakpoints.
        #[must_use]
        pub fn column_span_full(self) -> Self {
            self.column_span([($crate::schemas::Breakpoint::Default, $crate::schemas::Span::Full)])
        }

        /// Sets the starting column in the surrounding grid.
        #[must_use]
        pub fn column_start(mut $this, start: impl Into<$crate::schemas::GridSetting<usize>>) -> Self {
            $placement.start(start.into());
            $this
        }

        /// Sets visual order without changing keyboard or reading order.
        #[must_use]
        pub fn column_order(mut $this, order: impl Into<$crate::schemas::GridSetting<i32>>) -> Self {
            $placement.order(order.into());
            $this
        }

        /// Uses this component's width for its descendants' container queries.
        #[must_use]
        pub fn grid_container(mut $this, condition: impl Into<$crate::schemas::LayoutFlag>) -> Self {
            $placement.container(condition.into());
            $this
        }
    };
    (@spacing $this:ident, $layout:expr) => {
        /// Sets whether the schema's immediate children have space between them: `false` removes it.
        #[must_use]
        pub fn gap(mut $this, gap: impl Into<$crate::schemas::LayoutFlag>) -> Self {
            $layout.gap = Some(gap.into());
            $this
        }

        /// Clears the gap setting, deferring to the schema or its default.
        #[must_use]
        pub fn without_gap(mut $this) -> Self {
            $layout.gap = None;
            $this
        }

        /// Sets whether the space between the schema's immediate children is halved.
        #[must_use]
        pub fn dense(mut $this, dense: impl Into<$crate::schemas::LayoutFlag>) -> Self {
            $layout.dense = Some(dense.into());
            $this
        }

        /// Clears the density setting, deferring to the schema or its default.
        #[must_use]
        pub fn without_dense(mut $this) -> Self {
            $layout.dense = None;
            $this
        }
    };
    (@display $type:ty) => {
        $crate::component_builders!(@layout $type);
        impl $type {
            /// Sets the components inside this one: an array, a vector, or a closure that
            /// works them out from the [`Context`]($crate::Context), as
            /// [`CustomComponent::schema`]($crate::schemas::CustomComponent::schema) describes.
            #[must_use]
            pub fn schema<Kind>(
                mut self,
                components: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                self.component = self.component.schema(components);
                self
            }
        }
    };
    (@layout $type:ty) => {
        $crate::component_builders!(@leaf $type);
        impl $type {
            /// Overrides the body schema's column counts, as
            /// [`CustomComponent::columns`]($crate::schemas::CustomComponent::columns) does.
            #[must_use]
            pub fn columns(
                mut self,
                columns: impl Into<$crate::schemas::GridSetting<usize>>,
            ) -> Self {
                self.component = self.component.columns(columns);
                self
            }

            /// Overrides whether the body schema's immediate children have space between them,
            /// as [`CustomComponent::gap`]($crate::schemas::CustomComponent::gap) does.
            #[must_use]
            pub fn gap(mut self, gap: impl Into<$crate::schemas::LayoutFlag>) -> Self {
                self.component = self.component.gap(gap);
                self
            }

            /// Uses the gap setting on the body schema.
            #[must_use]
            pub fn without_gap(mut self) -> Self {
                self.component = self.component.without_gap();
                self
            }

            /// Overrides whether the space between the body schema's immediate children is
            /// halved, as [`CustomComponent::dense`]($crate::schemas::CustomComponent::dense) does.
            #[must_use]
            pub fn dense(mut self, dense: impl Into<$crate::schemas::LayoutFlag>) -> Self {
                self.component = self.component.dense(dense);
                self
            }

            /// Uses the density setting on the body schema.
            #[must_use]
            pub fn without_dense(mut self) -> Self {
                self.component = self.component.without_dense();
                self
            }

            /// Replaces a named child schema. The renderer receives it separately from the body.
            #[must_use]
            pub fn slot<Kind>(
                mut self,
                name: impl Into<String>,
                components: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                self.component = self.component.slot(name, components);
                self
            }
        }
    };
    (@attributes [$($generics:tt)*] $type:ty) => {
        impl<$($generics)*> $type {
            /// Sets HTML attributes for the component's outer element, replacing those set
            /// before, as [`CustomComponent::extra_attributes`]($crate::schemas::CustomComponent::extra_attributes)
            /// takes them.
            #[must_use]
            pub fn extra_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<
                        std::collections::BTreeMap<String, $crate::__private::serde_json::Value>,
                    >,
                >,
            ) -> Self {
                self.component = self.component.extra_attributes(attributes);
                self
            }

            /// Adds HTML attributes for the component's outer element to those set before, as
            /// [`CustomComponent::merge_extra_attributes`]($crate::schemas::CustomComponent::merge_extra_attributes)
            /// does.
            #[must_use]
            pub fn merge_extra_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<
                        std::collections::BTreeMap<String, $crate::__private::serde_json::Value>,
                    >,
                >,
            ) -> Self {
                self.component = self.component.merge_extra_attributes(attributes);
                self
            }

            /// Sets whether the component and everything inside it are hidden: a `bool`, a
            /// closure, or an [`Expression`]($crate::expression::Expression) that the browser follows as the user
            /// changes the form, such as `!state("has_company").is_true()`, as
            /// [`CustomComponent::hidden`]($crate::schemas::CustomComponent::hidden) describes.
            #[must_use]
            pub fn hidden(mut self, hidden: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.hidden(hidden);
                self
            }

            /// Sets whether this child grows inside a flex layout.
            #[must_use]
            pub fn grow(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.grow(condition);
                self
            }

            /// Restores the parent layout's default growth.
            #[must_use]
            pub fn without_grow(mut self) -> Self {
                self.component = self.component.without_grow();
                self
            }

            /// Sets whether the component shows, the opposite of `hidden()`.
            #[must_use]
            pub fn visible(mut self, visible: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.visible(visible);
                self
            }
        }
    };
    (@scope $type:ty) => {
        $crate::component_builders!(@scope [] $type);
    };
    (@attributes $type:ty) => {
        $crate::component_builders!(@attributes [] $type);
    };
    (@leaf $type:ty) => {
        $crate::component_builders!(@leaf [] $type);
    };
}

/// One component of a schema: a layout component such as [`Section`], content such as [`Text`],
/// a [`CustomComponent`], a [`Form`], or a field inside one. Each converts into it with `From`,
/// so a schema of components of different types takes `.into()`.
#[derive(Clone, Debug)]
pub struct Component(pub(crate) Arc<Inner>);

impl Component {
    /// Checks its setup: a field's [`Field::validate`], or the checks a custom component
    /// added with [`CustomComponent::validate_using`].
    pub(crate) fn validate(&self) -> Result<(), Vec<String>> {
        match &*self.0 {
            Inner::Node(node) => node.validate(),
            Inner::Field(field) => crate::forms::validate_field(&**field),
            Inner::Form(_) => Ok(()),
        }
    }

    pub(crate) fn upload_policy(&self) -> Option<&Upload> {
        match &*self.0 {
            Inner::Node(node) => node.upload.as_deref(),
            Inner::Field(field) => field.upload_policy(),
            Inner::Form(_) => None,
        }
    }
}

#[derive(Clone, Debug)]
pub(crate) enum Inner {
    Node(CustomComponent),
    Form(Form),
    Field(Arc<dyn Field>),
}

/// A component of the frontend's own type, rendered by the React component registered under it,
/// which [`Section`] and [`Text`] are built on too.
///
/// Build one with [`CustomComponent::new`], passing fixed props or a callback when they depend
/// on the request or the form's state. Give it methods that its React component calls on the
/// server with [`CustomComponent::method`].
#[derive(Clone, Debug)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "components opt into independent rendering capabilities"
)]
pub struct CustomComponent {
    #[cfg(feature = "database")]
    pub(crate) timeline_sources: Option<Arc<[Box<dyn TimelineSource>]>>,
    #[cfg(feature = "database")]
    pub(crate) presence: Option<Arc<presence::Settings>>,
    #[cfg(feature = "database")]
    pub(crate) relationship: Option<Arc<crate::persistence::model::RelationshipSubject>>,
    #[cfg(feature = "database")]
    pub(crate) relationship_binding: crate::persistence::model::RelationshipBinding,
    #[cfg(feature = "database")]
    pub(crate) relationship_condition: Option<Arc<Prop<bool>>>,
    pub(crate) realtime: Option<Arc<Prop<bool>>>,
    pub(crate) lazy_loaded: Option<Arc<Prop<bool>>>,
    pub(crate) lazy_loading_placeholder: Option<Arc<Prop<Option<HtmlString>>>>,
    /// An entry's lazy-loaded state settings.
    pub(crate) lazy_loaded_state: Option<Arc<crate::infolists::LazyLoadedState>>,
    pub(crate) polling_interval: Option<Arc<Prop<Option<Duration>>>>,
    pub(crate) subject_key: Option<Arc<Prop<String>>>,
    /// The slug of the resource whose list refreshes the component.
    #[cfg(feature = "database")]
    pub(crate) realtime_list: Option<String>,
    #[cfg(feature = "database")]
    pub(crate) list_subscription: Option<Arc<ListSubscription>>,
    /// Resource lists exposed by this table. `None` denotes the default list.
    #[cfg(feature = "database")]
    pub(crate) resource_reads: Arc<[(String, Option<String>)]>,
    pub(crate) table: Option<Arc<dyn ActionTable>>,
    pub(crate) filter_trigger: Option<Arc<FilterTrigger>>,
    #[cfg(feature = "agents")]
    pub(crate) table_controls: Option<Arc<Prop<Value>>>,
    pub(crate) subject: Option<Subject>,
    pub(crate) kind: String,
    pub(crate) key: Option<String>,
    pub(crate) placement: GridPlacement,
    /// The state path the components inside it nest their state under.
    pub(crate) state_path: Option<String>,
    pub(crate) props: NodeProps,
    /// Whether the component can render an example item without application callbacks.
    pub(crate) supports_local_items: bool,
    pub(crate) schema: Prop<Schema>,
    pub(crate) display_items: Option<Arc<DisplayItems>>,
    pub(crate) record_actions: Option<Arc<RecordActionSchema>>,
    pub(crate) layout: Layout,
    pub(crate) slots: Vec<Component>,
    pub(crate) id: Option<Box<Prop<String>>>,
    /// Shared, so the attributes few components set don't grow every component.
    pub(crate) extra_attributes: Arc<Vec<Prop<BTreeMap<String, Value>>>>,
    pub(crate) methods: BTreeMap<String, Method>,
    /// The result key under which a read method needs the current child schema.
    pub(crate) method_schema: Option<MethodSchema>,
    /// The placement that prevents descendants from binding fields to the surrounding form.
    pub(crate) field_restriction: Option<&'static str>,
    pub(crate) surfaces: Surfaces,
    pub(crate) uses_item_context: bool,
    pub(crate) is_action: bool,
    pub(crate) renders_disabled_state: bool,
    /// What only actions and action groups hold, behind one pointer so other components stay small.
    pub(crate) action: Option<Box<ActionNode>>,
    step: Option<Box<wizard::ValidationHooks>>,
    /// The triggers a slot gives the actions and action groups directly inside it.
    pub(crate) default_triggers: Option<Box<(Trigger, Trigger)>>,
    upload: Option<Arc<Upload>>,
    pub(crate) after_state_updated: Option<AfterStateUpdated>,
    pub(crate) authorized: Option<Arc<Prop<bool>>>,
    /// Whether it's hidden, with everything inside it.
    pub(crate) hidden: Prop<bool>,
    pub(crate) grow: Option<Prop<bool>>,
    /// Whether it's disabled, with every field inside it.
    pub(crate) disabled: Prop<bool>,
    /// The checks that `validate_using()` added.
    validators: Validators,
    /// The check that `validate_item_schema_using()` set.
    item_schema_validator: ItemSchemaValidator,
}

/// The settings of an action or action group node.
#[derive(Clone, Debug, Default)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "the node's settings are independent"
)]
pub(crate) struct ActionNode {
    pub(crate) writes: bool,
    pub(crate) default_subject: Option<Subject>,
    pub(crate) scoped_subject: Option<Subject>,
    pub(crate) parent_form: Option<ParentForm>,
    pub(crate) refresh_form: Option<RefreshForm>,
    pub(crate) form_component_to_save: Option<String>,
    /// Whether disabling the owner also blocks reads such as opening the action's form.
    pub(crate) requires_enabled_owner: bool,
    /// For an action group, whether it draws its actions in a dropdown menu, as it does unless
    /// it's a button group or has no dropdown.
    pub(crate) menu: Option<bool>,
    /// For an action, the registered definition it places.
    #[cfg(feature = "database")]
    pub(crate) registration: Option<Weak<Action>>,
    /// The definition before applying the page or table's action defaults.
    #[cfg(feature = "database")]
    pub(crate) host_action: Option<Arc<Action>>,
    /// For an action, whether its dialog may open from a URL, unless a callback or expression
    /// turns it off for the request.
    #[cfg(feature = "database")]
    pub(crate) opens_from_url: bool,
    /// For an action, whether it only navigates to a URL, without methods or surfaces.
    pub(crate) is_url_action: bool,
    /// For a bulk placement, its own settings, which replace the registered definition's.
    #[cfg(feature = "database")]
    pub(crate) bulk: Option<Arc<Action>>,
    /// Only this resource's table can read a receipt after the row disappears.
    #[cfg(feature = "database")]
    pub(crate) result_resource: Option<Arc<str>>,
    #[cfg(feature = "database")]
    pub(crate) file: Option<crate::actions::files::FileAction>,
}

#[derive(Clone, Debug, Default)]
pub(crate) struct RefreshForm {
    pub(crate) form: Option<String>,
    pub(crate) only: Option<Vec<String>>,
}

impl CustomComponent {
    pub(crate) fn action_node(&mut self) -> &mut ActionNode {
        self.action.get_or_insert_default()
    }

    /// Whether this is an action group, whose actions belong wherever the group is placed.
    #[cfg(feature = "database")]
    pub(crate) fn is_action_group(&self) -> bool {
        self.action
            .as_ref()
            .is_some_and(|action| action.menu.is_some())
    }

    #[cfg(feature = "database")]
    pub(crate) fn is_bulk_action(&self) -> bool {
        self.action.as_ref().is_some_and(|action| {
            action.bulk.is_some() || action.file.as_ref().is_some_and(|file| file.bulk)
        })
    }

    /// Whether this slot holds actions that can access their owning table.
    pub(crate) fn is_table_action_slot(&self) -> bool {
        self.kind == "slot"
            && matches!(
                self.key.as_deref(),
                Some("headerActions" | "toolbarActions" | "header" | "footer")
            )
    }

    pub(crate) fn parent_form(&self) -> Option<&ParentForm> {
        self.action
            .as_ref()
            .and_then(|action| action.parent_form.as_ref())
    }
}

type Validator = Arc<dyn Fn(&CustomComponent) -> Result<(), Vec<String>> + Send + Sync>;

type ItemSchemaCheck =
    dyn Fn(usize, Option<&Map<String, Value>>) -> laravel::Result<()> + Send + Sync;

/// A custom component's `validate_item_schema_using()` check.
#[derive(Clone, Default)]
struct ItemSchemaValidator(Option<Arc<ItemSchemaCheck>>);

impl fmt::Debug for ItemSchemaValidator {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(if self.0.is_some() { "Some(..)" } else { "None" })
    }
}

/// A custom component's `validate_using()` checks, in the order they were added.
#[derive(Clone, Default)]
struct Validators(Vec<Validator>);

impl fmt::Debug for Validators {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_list()
            .entries(self.0.iter().map(|_| ".."))
            .finish()
    }
}

impl CustomComponent {
    /// Creates a component of the frontend `kind`, such as `rating-summary`, with fixed props
    /// or a callback. Fixed props serialize to a JSON object, such as a struct, or `()` for none.
    /// A callback returns [`Props`] or a serializable value each time the page renders, from
    /// its [`Context`]: the request and the values of the form around it, which are empty
    /// outside a form. Send a [`Prop`] with [`Props::prop`] so the browser follows its
    /// [`Expression`](crate::expression::Expression), as [`Section`] does:
    ///
    /// ```no_run
    /// use filament::Context;
    /// use filament::schemas::CustomComponent;
    /// use serde_json::json;
    ///
    /// CustomComponent::new("greeting", |context: Context| async move {
    ///     Ok(json!({ "path": context.request().path() }))
    /// });
    /// ```
    ///
    /// # Panics
    ///
    /// Panics when fixed props don't serialize to a JSON object or `null`. Invalid callback
    /// results fail the request instead.
    #[must_use]
    pub fn new<Kind>(kind: impl Into<String>, props: impl Into<ComponentProps<Kind>>) -> Self {
        Self {
            #[cfg(feature = "database")]
            timeline_sources: None,
            #[cfg(feature = "database")]
            presence: None,
            #[cfg(feature = "database")]
            relationship: None,
            #[cfg(feature = "database")]
            relationship_binding: crate::persistence::model::RelationshipBinding::default(),
            #[cfg(feature = "database")]
            relationship_condition: None,
            realtime: None,
            lazy_loaded: None,
            lazy_loading_placeholder: None,
            lazy_loaded_state: None,
            polling_interval: None,
            subject_key: None,
            #[cfg(feature = "database")]
            realtime_list: None,
            #[cfg(feature = "database")]
            list_subscription: None,
            #[cfg(feature = "database")]
            resource_reads: Arc::default(),
            table: None,
            filter_trigger: None,
            #[cfg(feature = "agents")]
            table_controls: None,
            subject: None,
            kind: kind.into(),
            key: None,
            placement: GridPlacement::default(),
            state_path: None,
            props: props.into().0,
            supports_local_items: false,
            schema: Prop::fixed(Schema::default()),
            display_items: None,
            record_actions: None,
            layout: Layout::default(),
            slots: Vec::new(),
            id: None,
            extra_attributes: Arc::default(),
            methods: BTreeMap::new(),
            method_schema: None,
            field_restriction: None,
            surfaces: Surfaces::default(),
            uses_item_context: false,
            is_action: false,
            renders_disabled_state: false,
            action: None,
            step: None,
            default_triggers: None,
            upload: None,
            after_state_updated: None,
            authorized: None,
            hidden: Prop::fixed(false),
            grow: None,
            disabled: Prop::fixed(false),
            validators: Validators::default(),
            item_schema_validator: ItemSchemaValidator::default(),
        }
    }

    /// Adds a check of the component's setup, as Laravel PHP's `validate()` is: `validate`
    /// receives the component, whose settings it reads with getters such as
    /// [`get_key()`](Self::get_key), and returns each problem as a sentence about the
    /// component. The panel reports problems at startup, and a request fails when a component
    /// that a `schema()` callback returns has one. A check shouldn't run request callbacks.
    #[must_use]
    pub fn validate_using(
        mut self,
        validate: impl Fn(&Self) -> Result<(), Vec<String>> + Send + Sync + 'static,
    ) -> Self {
        self.validators.0.push(Arc::new(validate));
        self
    }

    /// Checks the immediate child count of each item that [`Self::display_items`] renders,
    /// including hidden children, as Laravel PHP's `validateItemSchema()` does. A fixed schema is
    /// checked without props at startup. Rendering supplies the component's resolved props,
    /// once for a fixed schema or for each item's schema from a callback.
    #[must_use]
    pub fn validate_item_schema_using(
        mut self,
        validate: impl Fn(usize, Option<&Map<String, Value>>) -> laravel::Result<()>
        + Send
        + Sync
        + 'static,
    ) -> Self {
        self.item_schema_validator = ItemSchemaValidator(Some(Arc::new(validate)));
        self
    }

    pub(crate) fn validate_item_schema(
        &self,
        count: usize,
        props: Option<&Map<String, Value>>,
    ) -> laravel::Result<()> {
        match &self.item_schema_validator.0 {
            Some(validate) => validate(count, props),
            None => Ok(()),
        }
    }

    fn assert_leaf(&self, allowed_slots: &[&str]) {
        let valid_slots = self.slots.iter().all(|slot| {
            matches!(&*slot.0, Inner::Node(node) if node.get_key().is_some_and(|name| allowed_slots.contains(&name)))
        });
        assert!(
            valid_slots
                && self.layout.is_default()
                && self.schema.value().is_some_and(
                    |schema| schema.components.is_empty() && schema.layout.is_default()
                ),
            "{} does not support child schemas",
            self.kind
        );
    }

    fn infer_key_from_heading(&mut self, heading: &Prop<String>) {
        if self.key.is_none()
            && let Some(slug) = heading
                .value()
                .map(|heading| heading.ascii().slug())
                .filter(|slug| !slug.is_empty())
        {
            self.key = Some(match self.nested_state_path() {
                Some(path) if !path.is_empty() => format!("{slug}::{path}::{}", self.kind),
                _ => format!("{slug}::{}", self.kind),
            });
        }
    }

    /// Whether the component uses a key to address itself or its content: for slots, methods,
    /// surfaces, lazy loading, a fixed lazy child schema, polling or real-time updates.
    pub(crate) fn needs_key(&self) -> bool {
        !self.slots.is_empty()
            || !self.methods.is_empty()
            || !self.surfaces.is_empty()
            || self.lazy_loaded.is_some()
            || self.lazy_loaded_state.is_some()
            || self.polling_interval.is_some()
            || self.has_realtime_configuration()
            || self
                .schema
                .value()
                .is_some_and(|schema| schema.lazy_loaded.is_some())
    }

    /// Whether `realtime()` or `realtime_list()` asks for real-time updates.
    pub(crate) fn has_realtime_configuration(&self) -> bool {
        #[cfg(feature = "database")]
        if self.realtime_list.is_some() {
            return true;
        }
        self.realtime.is_some()
    }

    /// Runs every check that `validate_using()` added.
    pub(crate) fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems: Vec<String> = self
            .validators
            .0
            .iter()
            .filter_map(|validate| validate(self).err())
            .flatten()
            .collect();
        #[cfg(feature = "database")]
        problems.extend(self.relationship_binding.problems(None));
        if self.realtime.as_deref().is_some_and(Prop::is_expression) {
            problems.push("realtime() does not accept an expression".to_owned());
        }
        if self.lazy_loaded.as_deref().is_some_and(Prop::is_expression) {
            problems.push("lazy_loaded() does not accept an expression".to_owned());
        }
        if let Some(lazy) = &self.lazy_loaded_state {
            problems.extend(lazy.problems());
        }
        if let Some(interval) = self.polling_interval.as_deref() {
            if interval.is_expression() {
                problems.push("poll() does not accept an expression".to_owned());
            }
            if let Some(Some(interval)) = interval.value()
                && let Err(problem) = polling_milliseconds(*interval)
            {
                problems.push(problem.to_owned());
            }
        }
        if self.subject_key.as_deref().is_some_and(Prop::is_expression) {
            problems.push("subject_key() does not accept an expression".to_owned());
        }
        #[cfg(feature = "database")]
        if self.realtime_list.is_some() && (self.kind == "table" || self.subject_key.is_some()) {
            problems.push(
                "realtime_list() requires a read-only component without subject_key(); tables follow their own resource list".to_owned(),
            );
        }
        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }

    /// The frontend type given to [`new()`](Self::new), such as `rating-summary`.
    #[must_use]
    pub fn get_kind(&self) -> &str {
        &self.kind
    }

    /// The key given to [`key()`](Self::key), if any.
    #[must_use]
    pub fn get_key(&self) -> Option<&str> {
        self.key.as_deref()
    }

    /// The state path given to [`state_path()`](Self::state_path), if any.
    #[must_use]
    pub fn get_state_path(&self) -> Option<&str> {
        self.state_path.as_deref()
    }

    /// The span given to `column_span()`.
    #[must_use]
    pub fn get_column_span(&self) -> &GridSetting<Span> {
        &self.placement.span
    }

    /// The components given to `schema()`, or `None` when a callback works them out.
    #[must_use]
    pub fn get_schema(&self) -> Option<&Schema> {
        self.schema.value()
    }

    /// Whether `schema()` takes the components from a callback.
    #[must_use]
    pub fn has_dynamic_schema(&self) -> bool {
        self.schema.value().is_none()
    }

    /// The components given to its named slots, such as a section's header.
    #[must_use]
    pub fn get_slots(&self) -> &[Component] {
        &self.slots
    }

    /// The component's methods, by name.
    #[must_use]
    pub fn get_methods(&self) -> &BTreeMap<String, Method> {
        &self.methods
    }

    /// The upload policy given to `upload()`, if any.
    #[must_use]
    pub fn get_upload(&self) -> Option<&Upload> {
        self.upload.as_deref()
    }

    pub(crate) fn with_item_context(mut self) -> Self {
        self.uses_item_context = true;
        self
    }

    /// Gives the actions directly inside it the trigger `action`, and the action groups
    /// directly inside it `group`, unless they set their own.
    pub(crate) fn default_triggers(mut self, action: Trigger, group: Trigger) -> Self {
        self.default_triggers = Some(Box::new((action, group)));
        self
    }

    pub(crate) fn small_action_triggers(self, name: &str) -> Self {
        let action = match name {
            "prefixActions" | "suffixActions" => IconButton::new().size(crate::Size::Small).into(),
            _ => Link::new().size(crate::Size::Small).into(),
        };
        self.default_triggers(action, IconButton::new().size(crate::Size::Small).into())
    }

    pub(crate) fn with_action_behavior(mut self) -> Self {
        self.is_action = true;
        self.renders_disabled_state = true;
        self.with_item_context()
    }

    /// Replaces a named modal owned by this keyed component.
    #[must_use]
    pub fn surface(mut self, name: impl Into<String>, modal: Modal) -> Self {
        self.surfaces.set(name.into(), Some(modal));
        self
    }

    /// Removes a named modal owned by this keyed component.
    #[must_use]
    pub fn without_surface(mut self, name: impl Into<String>) -> Self {
        self.surfaces.set(name.into(), None);
        self
    }

    /// Allows this keyed component to receive uploads and look up file metadata.
    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = Some(Arc::new(policy));
        self
    }

    /// Connects this component's state path and descendants to a singular relationship.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn relationship<M, Q>(
        mut self,
        relation: impl crate::persistence::LayoutRelationship<M, Q>,
    ) -> Self {
        relation.bind(&mut self);
        self.relationship = self.relationship_binding.subject(None);
        self
    }

    /// Adds child checks, server values, hooks or a custom save to the component's
    /// relationship. It may come before or after [`CustomComponent::relationship`].
    #[cfg(feature = "database")]
    #[must_use]
    pub fn relationship_persistence(
        mut self,
        persistence: impl Into<crate::persistence::RelationshipPersistence>,
    ) -> Self {
        self.relationship_binding.persistence(persistence);
        self.relationship = self.relationship_binding.subject(None);
        self
    }

    /// Chooses the type to create for a missing polymorphic record.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn relationship_related_model<E, T>(mut self, model: impl Into<Prop<T>>) -> Self
    where
        E: laravel::model::Morph,
        T: Into<Option<laravel::model::MorphType<E>>> + Clone + Send + Sync + 'static,
    {
        self.relationship_binding.related_model(model.into());
        self.relationship = self.relationship_binding.subject(None);
        self
    }

    /// Only update existing polymorphic records.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_relationship_related_model(mut self) -> Self {
        self.relationship_binding.without_related_model();
        self.relationship = self.relationship_binding.subject(None);
        self
    }

    /// A false condition deletes an owned record or unlinks an independent one.
    /// Absent or excluded data stays unchanged; reads never evaluate this.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn relationship_condition(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.relationship_condition = Some(Arc::new(condition.into()));
        self
    }

    /// Replaces the component's props with fixed values or a callback, as
    /// [`CustomComponent::new`] takes them, such as once a type built on it with
    /// [`component_builders!`](crate::component_builders) knows its settings.
    ///
    /// # Panics
    ///
    /// Panics when fixed props don't serialize to a JSON object or `null`.
    #[must_use]
    pub fn props<Kind>(mut self, props: impl Into<ComponentProps<Kind>>) -> Self {
        self.props = props.into().0;
        self
    }

    /// Sets the outer element's HTML ID to text or a closure's result, without changing the key.
    #[must_use]
    pub fn id(mut self, id: impl Into<Prop<String>>) -> Self {
        self.id = Some(Box::new(id.into()));
        self
    }

    /// Clears the HTML ID set by `id()`.
    #[must_use]
    pub fn without_id(mut self) -> Self {
        self.id = None;
        self
    }

    /// Sets HTML attributes for the component's outer element, such as
    /// `[("data-kind", "summary")]`, replacing those set before: pairs, a map, a `json!`
    /// object, or a closure that works them out from the [`Context`]. A value that isn't a JSON
    /// object panics. A value is text, a number, `true`, which adds
    /// the attribute without a value, or `false` or `null`, which leave it out. The element's own
    /// attributes win, except `class`, which joins them, and the browser ignores event handler
    /// attributes.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes = Arc::new(vec![attributes.into()]);
        self
    }

    /// Adds HTML attributes for the component's outer element to those set before, as
    /// [`extra_attributes()`](Self::extra_attributes) takes them. A later `class` joins an
    /// earlier one, other names replace earlier values, and `false` or `null` removes one.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        Arc::make_mut(&mut self.extra_attributes).push(attributes.into());
        self
    }

    /// Sets whether the component and everything inside it are hidden: a `bool`, a closure that
    /// works it out from the [`Context`] each time the form renders, submits or runs a method, or
    /// an [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form.
    /// Hidden components don't render, their fields aren't validated or submitted, and their
    /// methods can't be called. They keep their place, so they show there again.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden = hidden.into();
        self
    }

    /// Sets whether this child grows inside a flex layout: a boolean, callback or expression.
    #[must_use]
    pub fn grow(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grow = Some(condition.into());
        self
    }

    /// Restores the parent layout's default growth.
    #[must_use]
    pub fn without_grow(mut self) -> Self {
        self.grow = None;
        self
    }

    /// Defers this keyed, read-only component until it enters the viewport.
    #[must_use]
    pub fn lazy_loaded(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.lazy_loaded = (condition.value() != Some(&false)).then(|| Arc::new(condition));
        self
    }

    /// Shows decorative HTML while loading. A callback may return `None` for the default indicator.
    #[must_use]
    pub fn lazy_loading_placeholder(
        mut self,
        placeholder: impl Into<Prop<Option<HtmlString>>>,
    ) -> Self {
        self.lazy_loading_placeholder = Some(Arc::new(placeholder.into()));
        self
    }

    /// Restores the default loading indicator.
    #[must_use]
    pub fn without_lazy_loading_placeholder(mut self) -> Self {
        self.lazy_loading_placeholder = None;
        self
    }

    /// Refreshes this keyed, read-only page component when its subject changes.
    /// Accepts a boolean or a server callback. Pass `false` to stop receiving updates.
    #[must_use]
    pub fn realtime(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.realtime = (condition.value() != Some(&false)).then(|| Arc::new(condition));
        self
    }

    /// Refreshes this keyed, read-only component at an interval, including inside forms.
    /// Accepts a duration in whole milliseconds, from 1 through 2147483647, or a server
    /// callback returning `Some(duration)` to poll or `None` to stop. Expressions aren't supported.
    #[must_use]
    pub fn poll(mut self, interval: impl Into<Prop<Option<Duration>>>) -> Self {
        let interval = interval.into();
        self.polling_interval = (interval.value() != Some(&None)).then(|| Arc::new(interval));
        self
    }

    /// Removes the polling interval, including a previously configured callback.
    #[must_use]
    pub fn without_polling(mut self) -> Self {
        self.polling_interval = None;
        self
    }

    /// Identifies the resolved subject for real-time updates with an application-wide key.
    /// Accepts a nonempty string or a server callback instead of using a model's identity.
    #[must_use]
    pub fn subject_key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.subject_key = Some(Arc::new(key.into()));
        self
    }

    /// Restores automatic model identification for real-time updates.
    #[must_use]
    pub fn without_subject_key(mut self) -> Self {
        self.subject_key = None;
        self
    }

    /// Refreshes this keyed, read-only page component after a committed change to any record
    /// of the resource with this slug, without `realtime()`. Viewers who can't view the
    /// resource's records don't receive its changes.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn realtime_list(mut self, resource: impl Into<String>) -> Self {
        self.realtime_list = Some(resource.into());
        self
    }

    /// Stops refreshing this component after changes to a resource's records.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_realtime_list(mut self) -> Self {
        self.realtime_list = None;
        self
    }

    /// Replaces the inherited subject and starts a fresh lookup root. State paths never select
    /// records.
    #[must_use]
    pub fn subject(mut self, subject: impl Into<Subject>) -> Self {
        self.subject = Some(subject.into());
        self
    }

    /// Clears the inherited subject for this component and its children.
    #[must_use]
    pub fn without_subject(mut self) -> Self {
        self.subject = Some(Subject::none());
        self
    }

    pub(crate) fn subject_binding(&self) -> Option<&Subject> {
        #[cfg(feature = "database")]
        if let Some(relationship) = &self.relationship {
            return Some(&relationship.subject);
        }
        self.subject.as_ref()
    }

    /// Sets whether the component shows, the opposite of [`CustomComponent::hidden`].
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.hidden = !visible.into();
        self
    }

    /// Sets whether every field inside the component, and its writing methods, are disabled, as
    /// a field's `disabled()` does, and takes what [`CustomComponent::hidden`] takes. The form's
    /// state comes from the browser, so decide from [`Context::request`], such as the user's
    /// permissions, when it protects values.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.disabled = disabled.into();
        self
    }

    /// Sets the key that addresses the component on its page, for its methods and for partial
    /// renders. Keys nest: a component's absolute key is the keys of the keyed components around it,
    /// such as a form or a section with a key, each followed by a `.`, and then its own, such as
    /// `settings.preview`. Components without a key, such as most sections, add nothing to the
    /// keys inside them. The frontend receives the absolute key as the node's `key`.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.key = Some(key.into());
        self
    }

    crate::component_builders!(@grid self, self.placement);

    /// The state path the component nests its children under: its own, or for a singular
    /// relationship without one, the relationship's name, as `state_path()` documents.
    pub(crate) fn nested_state_path(&self) -> Option<&str> {
        #[cfg(feature = "database")]
        if self.state_path.is_none() {
            return self
                .relationship
                .as_ref()
                .map(|relationship| relationship.name);
        }
        self.state_path.as_deref()
    }

    /// Nests fields and entries inside the component under `path`. With `state_path("address")`,
    /// a `city` field or entry reads `address.city`. Entries read an inherited JSON subject
    /// relative to where it was bound, and form previews always use the full field path.
    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = Some(path.into());
        self
    }

    /// Replaces the component's methods, including any added with [`Self::method`] or
    /// [`Self::write_method`]. Use this to configure a [`Method`] before registering it.
    #[must_use]
    pub fn methods(
        mut self,
        methods: impl IntoIterator<Item = (impl Into<String>, Method)>,
    ) -> Self {
        self.methods = methods
            .into_iter()
            .map(|(name, method)| (name.into(), method))
            .collect();
        self
    }

    /// Adds a method that the component's React component calls on the server after the page
    /// renders, such as to load data as the user types. It needs [`CustomComponent::key`]. The
    /// method receives a [`Context`], with the request and the values of the form around the
    /// component (empty outside a form), and the JSON arguments the browser sent, decoded into
    /// `A`, such as a struct with a field for each one; arguments that don't fit `A` fail with a
    /// `422`. A method without arguments takes `serde::de::IgnoredAny`. The browser receives the
    /// result as JSON. Methods only read: they may run alongside the form's other requests, so
    /// changes to [`Context::state`] are dropped, the user's pending changes stay pending, and
    /// nothing renders again.
    ///
    /// The state and the arguments come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them:
    ///
    /// ```no_run
    /// use filament::Context;
    /// use filament::schemas::CustomComponent;
    /// use serde::Deserialize;
    /// use serde_json::json;
    ///
    /// #[derive(Deserialize)]
    /// struct TransformText {
    ///     text: String,
    /// }
    ///
    /// CustomComponent::new("text-transform", ())
    ///     .key("transform")
    ///     .method("uppercase", |_: Context, arguments: TransformText| async move {
    ///         Ok(json!({ "text": arguments.text.to_uppercase() }))
    ///     });
    /// ```
    #[must_use]
    pub fn method<A, R, F, Fut>(mut self, name: impl Into<String>, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.methods.insert(name.into(), Method::new(method));
        self
    }

    /// Adds a method that changes the form's state, such as to fill fields from a template.
    /// Like [`CustomComponent::method`], it needs [`CustomComponent::key`] and takes the JSON
    /// arguments the browser sent. It runs in turn with the form's other changes: the hooks of
    /// the user's pending changes run first, then the method, which sets values through
    /// [`Context::set`] or [`Context::state`], then the hooks of the components around it.
    /// The browser receives the values that changed and the form rendered again.
    ///
    /// Outside a form it has no values to change.
    #[must_use]
    pub fn write_method<A, R, F, Fut>(mut self, name: impl Into<String>, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.methods.insert(name.into(), Method::write(method));
        self
    }

    /// Runs `hook` after a field inside the component changes, once that field's own hooks ran. It
    /// reads and sets values as a field's `after_state_updated()` does, relative to where the
    /// component is, and its [`Context::old`] is `null`. It runs once in a request, however many
    /// fields inside it changed, after their own hooks and before those of the components around
    /// it.
    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_state_updated = AfterStateUpdated::add(
            self.after_state_updated.take(),
            AfterStateUpdated::new(hook),
        );
        self
    }

    /// Removes all hooks added to this component with `after_state_updated()`.
    #[must_use]
    pub fn clear_after_state_updated_hooks(mut self) -> Self {
        self.after_state_updated = None;
        self
    }

    /// Sets the components inside this one: an array, a vector, a tuple of up to 16 components of
    /// different types, a [`Schema`], or a closure that returns any of these from the
    /// [`Context`] each time the form renders, submits or runs a method, such as different fields for
    /// each type of account. Make the fields the closure reads `live()` to show the change at once.
    ///
    /// A field that appears starts with its default, and one that disappears leaves the form's
    /// state, validation and submission. A closure's components' keys can't be checked when the
    /// app starts, so two with the same key fail the request instead.
    ///
    /// The values it reads come from the browser, so a user can make any of its branches appear,
    /// submit the values of its fields and call their methods. Decide what the user may change from
    /// [`Context::request`], such as their permissions, never from the form's state alone.
    #[must_use]
    pub fn schema<Kind>(mut self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.schema = components.into().0;
        self
    }

    /// Renders [`Self::schema`] once per read-only item instead of once for the component.
    /// Slots still render once outside the items. Items cannot contain fields, forms,
    /// actions, surfaces, persistence mappings or component methods.
    #[must_use]
    pub fn display_items(mut self, items: DisplayItems) -> Self {
        self.display_items = Some(Arc::new(items));
        self
    }

    /// Overrides the body schema's column counts, even when [`Self::schema`] is called later
    /// or returns a schema from a callback. Accepts the same values as [`Schema::columns`].
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<GridSetting<usize>>) -> Self {
        self.layout.columns.merge(columns.into());
        self
    }

    crate::component_builders!(@spacing self, self.layout);

    /// Replaces a named child schema, accepting the same inputs as [`Self::schema`].
    /// The slot name adds a level to child keys and state paths. Slot callbacks read the
    /// owner's child state scope; components inside read the slot's nested scope.
    ///
    /// # Panics
    ///
    /// Panics unless the name starts with an ASCII letter and contains only ASCII letters,
    /// digits, underscores or hyphens.
    #[must_use]
    pub fn slot<Kind>(
        self,
        name: impl Into<String>,
        components: impl Into<ComponentSchema<Kind>>,
    ) -> Self {
        self.with_slot(&name.into(), components.into().0, false)
    }

    pub(crate) fn small_slot<Kind>(
        self,
        name: &str,
        components: impl Into<ComponentSchema<Kind>>,
    ) -> Self {
        self.with_slot(name, components.into().0, true)
    }

    pub(crate) fn content_slot(name: &str, components: Prop<Schema>) -> Self {
        let mut slot = Self::new("slot", serde_json::json!({ "slot": name }))
            .key(name)
            .state_path(name);
        slot.schema = components;
        slot
    }

    pub(crate) fn with_slot(mut self, name: &str, components: Prop<Schema>, small: bool) -> Self {
        assert!(
            name.as_bytes().first().is_some_and(u8::is_ascii_alphabetic)
                && name
                    .bytes()
                    .all(|character| character.is_ascii_alphanumeric()
                        || character == b'_'
                        || character == b'-'),
            "invalid slot name"
        );
        if matches!(
            self.kind.as_str(),
            "text-entry"
                | "icon-entry"
                | "color-entry"
                | "image-entry"
                | "repeatable-entry"
                | "key-value-entry"
        ) {
            assert!(
                matches!(
                    name,
                    "aboveLabel"
                        | "belowLabel"
                        | "beforeLabel"
                        | "afterLabel"
                        | "aboveContent"
                        | "belowContent"
                        | "beforeContent"
                        | "afterContent"
                ) || (self.kind == "text-entry"
                    && matches!(name, "prefixActions" | "suffixActions")),
                "unsupported slot [{name}] on [{}]",
                self.kind
            );
        }
        let mut slot = Self::content_slot(name, components);
        if small {
            slot = slot.small_action_triggers(name);
        }
        if let Some(existing) = self
            .slots
            .iter_mut()
            .find(|component| matches!(&*component.0, Inner::Node(node) if node.key.as_deref() == Some(name)))
        {
            if small && matches!(name, "prefixActions" | "suffixActions")
                && let Inner::Node(previous) = &*existing.0
            {
                slot.schema = hint::action_schema(&[previous.schema.clone(), slot.schema]);
            }
            *existing = slot.into();
        } else {
            self.slots.push(slot.into());
        }
        self
    }

    /// Removes the slot called `name`, if there is one.
    #[must_use]
    pub(crate) fn without_slot(mut self, name: &str) -> Self {
        self.slots.retain(
            |component| !matches!(&*component.0, Inner::Node(node) if node.key.as_deref() == Some(name)),
        );
        self
    }
}

impl From<CustomComponent> for Component {
    fn from(component: CustomComponent) -> Self {
        Self(Arc::new(Inner::Node(component)))
    }
}

pub(crate) type RenderFn = Arc<dyn Fn(Context) -> CallbackFuture<Props> + Send + Sync>;

pub(crate) type MethodFn =
    Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<MethodResponse> + Send + Sync>;

type MethodSchema = fn(&str, &Value, &str) -> Option<&'static str>;

pub(crate) struct MethodResponse {
    pub(crate) result: Value,
    pub(crate) replacement: Option<Value>,
    /// Kept on the server for feedback after a modal hands off its input.
    #[cfg(feature = "database")]
    pub(crate) saved_record: Option<crate::subject::Instance>,
}

impl MethodResponse {
    pub(crate) fn write_to(self, response: &mut Value) {
        response["result"] = self.result;
        if let Some(replacement) = self.replacement {
            response["replacement"] = replacement;
        }
    }
}

impl From<Value> for MethodResponse {
    fn from(result: Value) -> Self {
        Self {
            result,
            replacement: None,
            #[cfg(feature = "database")]
            saved_record: None,
        }
    }
}

impl From<MethodResponse> for Value {
    fn from(method: MethodResponse) -> Self {
        let mut response = Self::Object(Map::new());
        method.write_to(&mut response);
        response
    }
}

/// Distinguishes a successful write with an unusable result from a failed callback.
#[derive(Debug)]
pub(crate) struct ResultSerializationError(pub(crate) serde_json::Error);

impl fmt::Display for ResultSerializationError {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(
            formatter,
            "the callback's result doesn't serialize to JSON: {}",
            self.0
        )
    }
}

impl Error for ResultSerializationError {}

/// Keep malformed method arguments distinct from correctable input errors returned by an action.
#[derive(Debug)]
pub(crate) struct InvalidArguments(pub(crate) &'static str);

impl InvalidArguments {
    pub(crate) fn input(&self) -> InvalidInput {
        InvalidInput::new().with("arguments", crate::localization::get(self.0))
    }

    pub(crate) fn error(self, context: &Context) -> laravel::Error {
        if context.is_handoff() {
            return self.input().into();
        }
        self.into()
    }
}

impl fmt::Display for InvalidArguments {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&crate::localization::get(self.0))
    }
}

impl Error for InvalidArguments {}

/// A method of a component that its React component calls on the server, which takes its JSON
/// arguments and returns its JSON result: one that reads, made with [`Method::new`], or one
/// that changes the form's state, made with [`Method::write`]. Custom fields return theirs
/// from [`Field::methods`](crate::forms::Field::methods()).
#[derive(Clone)]
pub struct Method {
    pub(crate) function: MethodFn,
    pub(crate) mode: MethodMode,
    pub(crate) validate_parent: bool,
    /// Settle pending edits before the method validates a narrower scope itself.
    pub(crate) settle_pending: bool,
}

impl Method {
    /// A method that only reads, as [`CustomComponent::method`] describes: it receives the
    /// [`Context`] and the JSON arguments decoded into `A`, failing with a `422` when they
    /// don't fit it, and returns a result the browser receives as JSON.
    pub fn new<A, R, F, Fut>(method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        Self::decoding(MethodMode::Read, method)
    }

    /// A method that changes the form's state, as [`CustomComponent::write_method`] describes,
    /// such as a repeater's `add`. A disabled field's writing methods fail with a `403`.
    pub fn write<A, R, F, Fut>(method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        Self::decoding(MethodMode::Write, method)
    }

    /// Runs pending container and form update hooks before this writing method and checks
    /// access again. Use this before [`Context::validate_schema`] to validate the updated draft.
    #[must_use]
    pub fn settle_updates(mut self, enabled: bool) -> Self {
        self.settle_pending = enabled;
        self
    }

    fn decoding<A, R, F, Fut>(mode: MethodMode, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        let function: MethodFn = Arc::new(move |context, arguments| {
            let arguments = match serde_json::from_value::<A>(Value::Object(arguments)) {
                Ok(arguments) => arguments,
                Err(error) => {
                    // Where they didn't fit stays in the log, but not serde's message, which
                    // may quote what the user sent, such as a password.
                    tracing::debug!(
                        category = ?error.classify(),
                        line = error.line(),
                        column = error.column(),
                        "A component method's arguments are invalid."
                    );
                    let invalid =
                        InvalidArguments("filament-forms::validation.items.invalid_arguments")
                            .error(&context);
                    return Box::pin(async move { Err(invalid) });
                }
            };
            let action = context.action.clone();
            let future = method(context, arguments);

            Box::pin(async move {
                match serde_json::to_value(future.await?) {
                    Ok(result) => Ok(result.into()),
                    // Only the final outcome after `after()` determines whether the result is used.
                    Err(error) if let Some(action) = action => {
                        lock(&action).serialization_error = Some(error);
                        Ok(Value::Null.into())
                    }
                    Err(error) => Err(ResultSerializationError(error).into()),
                }
            })
        });

        Self {
            function,
            mode,
            validate_parent: false,
            settle_pending: false,
        }
    }

    pub(crate) fn call(
        &self,
        context: Context,
        arguments: Map<String, Value>,
    ) -> CallbackFuture<MethodResponse> {
        if self.validate_parent && context.parent_data().is_none() {
            return Box::pin(async {
                Err(laravel::Error::msg(
                    "validate_parent_form() requires a surrounding form",
                ))
            });
        }
        (self.function)(context, arguments)
    }
}

impl fmt::Debug for Method {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Method").finish_non_exhaustive()
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum MethodMode {
    Read,
    Write,
    Action,
    Isolated,
    Apply,
}

impl MethodMode {
    pub(crate) fn writes(self) -> bool {
        matches!(self, Self::Write | Self::Action | Self::Apply)
    }
}

/// Fixed props or a callback accepted by [`CustomComponent::new`] and [`CustomComponent::props`].
///
/// Pass a serializable value or a callback directly; `Kind` is inferred to distinguish them.
pub struct ComponentProps<Kind>(NodeProps, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for ComponentProps<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}

impl<T: Serialize> From<T> for ComponentProps<()> {
    fn from(props: T) -> Self {
        Self(NodeProps::fixed(props), PhantomData)
    }
}

impl<F, Fut, P> From<F> for ComponentProps<(Fut, P)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<P>> + Send + 'static,
    P: IntoProps,
{
    fn from(render: F) -> Self {
        Self(NodeProps::render(render), PhantomData)
    }
}

/// A custom component's props: fixed, or rendered for each request.
#[derive(Clone)]
pub(crate) enum NodeProps {
    Invalid(&'static str),
    Static(Map<String, Value>),
    Render(RenderFn),
}

impl NodeProps {
    /// Fixed props, from a value that serializes to a JSON object.
    ///
    /// # Panics
    ///
    /// Panics when `props` doesn't serialize to a JSON object.
    pub(crate) fn fixed(props: impl Serialize) -> Self {
        Self::Static(
            props
                .into_props()
                .expect("a component's props serialize to a JSON object")
                .values,
        )
    }

    /// Props that `render` returns from the [`Context`] each time the component renders.
    pub(crate) fn render<F, Fut, P>(render: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: IntoProps,
    {
        Self::Render(Arc::new(move |context| {
            let future = render(context);
            Box::pin(async move { future.await?.into_props() })
        }))
    }

    /// The props for this render.
    pub(crate) async fn resolve(&self, context: Context) -> laravel::Result<Props> {
        match self {
            Self::Invalid(error) => Err(laravel::Error::msg(*error)),
            Self::Static(props) => Ok(props.clone().into()),
            Self::Render(render) => render(context).await,
        }
    }
}

impl fmt::Debug for NodeProps {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            NodeProps::Invalid(error) => formatter.debug_tuple("Invalid").field(error).finish(),
            NodeProps::Static(props) => formatter.debug_tuple("Static").field(props).finish(),
            NodeProps::Render(_) => formatter.debug_struct("Render").finish_non_exhaustive(),
        }
    }
}

/// A component as the frontend receives it: the `type` that selects its React component, that
/// component's props, and any child components.
#[derive(Default, Serialize)]
pub(crate) struct Node {
    #[serde(rename = "type")]
    pub(crate) kind: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) key: Option<String>,
    /// Whether the component is hidden, so the frontend keeps its place for when it shows.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub(crate) hidden: bool,
    /// The expression that hides the component in the browser as the user changes the form.
    #[serde(rename = "hiddenWhen", skip_serializing_if = "Option::is_none")]
    pub(crate) hidden_when: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) grow: Option<bool>,
    #[serde(rename = "growWhen", skip_serializing_if = "Option::is_none")]
    pub(crate) grow_when: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) realtime: Option<crate::realtime::Subscription>,
    #[serde(rename = "pollingInterval", skip_serializing_if = "Option::is_none")]
    pub(crate) polling_interval: Option<u32>,
    /// The page-state paths the component's data reads, such as `pageFilters`, which the
    /// browser refreshes it for when they change.
    #[serde(rename = "pageState", skip_serializing_if = "Vec::is_empty")]
    pub(crate) page_state: Vec<String>,
    #[serde(rename = "lazyLoaded", skip_serializing_if = "Option::is_none")]
    pub(crate) lazy_loaded: Option<Value>,
    #[serde(rename = "itemsFrom", skip_serializing_if = "Option::is_none")]
    pub(crate) items_from: Option<String>,
    pub(crate) props: Map<String, Value>,
    /// The expressions of its props, by name, which the browser follows.
    #[serde(skip_serializing_if = "Map::is_empty")]
    pub(crate) expressions: Map<String, Value>,
    #[serde(skip_serializing_if = "Map::is_empty")]
    pub(crate) surfaces: Map<String, Value>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub(crate) schema: Vec<Node>,
    #[serde(
        rename = "schemaLayout",
        skip_serializing_if = "SchemaLayout::is_default"
    )]
    pub(crate) schema_layout: SchemaLayout,
    #[serde(flatten)]
    pub(crate) grid: layout::GridProps,
}

impl Node {
    pub(crate) async fn with_growth(
        mut self,
        grow: Option<&Prop<bool>>,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Self> {
        if let Some(grow) = grow {
            self.grow = Some(grow.resolve_in(context, state).await?);
            self.grow_when = grow.expression_at(context.container_levels());
        }
        Ok(self)
    }
}

pub(crate) fn polling_milliseconds(interval: Duration) -> Result<u32, &'static str> {
    u32::try_from(interval.as_millis())
        .ok()
        .filter(|milliseconds| (1..=2_147_483_647).contains(milliseconds))
        .filter(|milliseconds| Duration::from_millis(u64::from(*milliseconds)) == interval)
        .ok_or("a polling interval must be between 1 and 2147483647 whole milliseconds")
}
