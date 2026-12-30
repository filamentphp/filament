use serde_json::json;

use super::{Breakpoint, Component, ComponentSchema, CustomComponent, trigger};
use crate::props::{Prop, Props};
use crate::{Alignment, Context, VerticalAlignment};

/// Arranges ordinary child components in a responsive flex layout.
pub type Flex = FlexLayout<false>;

/// Arranges table controls and ordinary schema components in a responsive row.
pub type Toolbar = FlexLayout<true>;

/// The shared layout for a flex container or table toolbar.
#[derive(Clone, Debug)]
pub struct FlexLayout<const TOOLBAR: bool> {
    component: CustomComponent,
    from: Prop<Breakpoint>,
    alignment: Prop<Alignment>,
    vertical_alignment: Prop<VerticalAlignment>,
}

crate::component_builders!(Flex);
crate::component_builders!(Toolbar);

impl<const TOOLBAR: bool> FlexLayout<TOOLBAR> {
    /// Creates a flex layout from fixed components or a schema callback.
    #[must_use]
    pub fn new<Kind>(schema: impl Into<ComponentSchema<Kind>>) -> Self {
        Self {
            component: CustomComponent::new(if TOOLBAR { "table-toolbar" } else { "flex" }, ())
                .schema(schema),
            from: Breakpoint::Default.into(),
            alignment: Alignment::Start.into(),
            vertical_alignment: VerticalAlignment::Start.into(),
        }
    }

    /// Sets the viewport breakpoint from which children share a row.
    #[must_use]
    pub fn from(mut self, breakpoint: impl Into<Prop<Breakpoint>>) -> Self {
        self.from = breakpoint.into();
        self
    }

    /// Restores a row at every viewport width.
    #[must_use]
    pub fn without_from(self) -> Self {
        self.from(Breakpoint::Default)
    }

    /// Sets horizontal alignment to a value, callback or browser expression.
    #[must_use]
    pub fn alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.alignment = alignment.into();
        self
    }

    /// Aligns children at the logical start, restoring the default alignment.
    #[must_use]
    pub fn align_start(self) -> Self {
        self.alignment(Alignment::Start)
    }

    /// Centers children horizontally.
    #[must_use]
    pub fn align_center(self) -> Self {
        self.alignment(Alignment::Center)
    }

    /// Aligns children at the logical end.
    #[must_use]
    pub fn align_end(self) -> Self {
        self.alignment(Alignment::End)
    }

    /// Distributes children with space between them.
    #[must_use]
    pub fn align_between(self) -> Self {
        self.alignment(Alignment::Between)
    }

    /// Distributes children with space between them.
    #[must_use]
    pub fn align_justify(self) -> Self {
        self.alignment(Alignment::Justify)
    }

    /// Aligns children at the logical start, like `align_start()`.
    #[must_use]
    pub fn align_left(self) -> Self {
        self.alignment(Alignment::Left)
    }

    /// Aligns children at the logical end, like `align_end()`.
    #[must_use]
    pub fn align_right(self) -> Self {
        self.alignment(Alignment::Right)
    }

    /// Sets vertical alignment to a value, callback or browser expression.
    #[must_use]
    pub fn vertical_alignment(mut self, alignment: impl Into<Prop<VerticalAlignment>>) -> Self {
        self.vertical_alignment = alignment.into();
        self
    }

    /// Aligns children at the top, restoring the default vertical alignment.
    #[must_use]
    pub fn vertically_align_start(self) -> Self {
        self.vertical_alignment(VerticalAlignment::Start)
    }

    /// Centers children vertically.
    #[must_use]
    pub fn vertically_align_center(self) -> Self {
        self.vertical_alignment(VerticalAlignment::Center)
    }

    /// Aligns children at the bottom.
    #[must_use]
    pub fn vertically_align_end(self) -> Self {
        self.vertical_alignment(VerticalAlignment::End)
    }
}

impl<const TOOLBAR: bool> From<FlexLayout<TOOLBAR>> for Component {
    fn from(flex: FlexLayout<TOOLBAR>) -> Self {
        let FlexLayout {
            mut component,
            from,
            alignment,
            vertical_alignment,
        } = flex;
        component.supports_local_items =
            from.is_local() && alignment.is_local() && vertical_alignment.is_local();

        if let (Some(from), Some(alignment), Some(vertical_alignment)) =
            (from.value(), alignment.value(), vertical_alignment.value())
            && Breakpoint::is_viewport(&json!(from))
        {
            return component
                .props(json!({
                    "from": from,
                    "alignment": alignment,
                    "verticalAlignment": vertical_alignment,
                }))
                .into();
        }

        component
            .props(move |context: Context| {
                let (from, alignment, vertical_alignment) =
                    (from.clone(), alignment.clone(), vertical_alignment.clone());
                async move {
                    let props = Props::new().prop("from", &from, &context).await?;
                    trigger::check(&props, "from", Some(&from), &Breakpoint::is_viewport, false)?;
                    props
                        .prop("alignment", &alignment, &context)
                        .await?
                        .prop("verticalAlignment", &vertical_alignment, &context)
                        .await
                }
            })
            .into()
    }
}
