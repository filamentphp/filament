use std::fmt;
use std::marker::PhantomData;

/// Every variant of a fieldless enum, in declaration order, such as to make each one a select's
/// option.
///
/// Derive it with `#[derive(filament::Variants)]`, which rejects variants with fields. Besides
/// [`VARIANTS`](Variants::VARIANTS), the derive defines a constant named like the enum, a
/// [`VariantsOf`], so a select takes the enum itself:
///
/// ```
/// use filament::forms::Select;
/// use filament::{HasLabel, Variants};
///
/// #[derive(Clone, Copy, serde::Serialize, serde::Deserialize, Variants)]
/// #[serde(rename_all = "snake_case")]
/// enum Status {
///     Draft,
///     Published,
/// }
///
/// impl HasLabel for Status {
///     fn label(&self) -> String {
///         match self {
///             Self::Draft => "Draft",
///             Self::Published => "Published",
///         }
///         .to_owned()
///     }
/// }
///
/// assert_eq!(Status::VARIANTS.len(), 2);
///
/// let every_status = Select::new("status").options(Status);
/// let some_statuses = Select::new("status").options(&Status::VARIANTS[..1]);
/// ```
///
/// Importing the enum imports the constant too. A generic enum has no constant, since constants
/// can't be generic; pass its `VARIANTS` instead.
pub trait Variants: Sized + 'static {
    /// Every variant, in declaration order.
    const VARIANTS: &'static [Self];
}

/// Every variant of `T`, as a value: what `#[derive(Variants)]` names like the enum, so
/// `.options(Status)` makes each variant an option.
pub struct VariantsOf<T>(PhantomData<fn() -> T>);

impl<T> VariantsOf<T> {
    /// What `#[derive(Variants)]` defines its constant with.
    #[doc(hidden)]
    #[must_use]
    pub const fn new() -> Self {
        Self(PhantomData)
    }
}

impl<T> Clone for VariantsOf<T> {
    fn clone(&self) -> Self {
        *self
    }
}

impl<T> Copy for VariantsOf<T> {}

impl<T> fmt::Debug for VariantsOf<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("VariantsOf")
    }
}
