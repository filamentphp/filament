/// A value that labels itself, such as an enum's variant, so a
/// [`Select`](crate::forms::Select) can take its variants as options.
///
/// ```
/// use filament::HasLabel;
/// use filament::forms::Select;
/// use laravel::Enum;
///
/// #[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
/// #[serde(rename_all = "snake_case")]
/// enum OrderStatus {
///     Pending,
///     Shipped,
/// }
///
/// impl HasLabel for OrderStatus {
///     fn label(&self) -> String {
///         match self {
///             Self::Pending => "Pending",
///             Self::Shipped => "Shipped",
///         }
///         .to_owned()
///     }
/// }
///
/// Select::new("status").options(OrderStatus::VARIANTS);
/// ```
pub trait HasLabel {
    /// The text the user sees for the value.
    fn label(&self) -> String;
}
