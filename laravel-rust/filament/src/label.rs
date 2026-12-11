/// A value with a label the user sees, such as an enum whose variants are a select's options.
///
/// A [`Select`](crate::forms::Select) takes values that implement it and [`Serialize`](serde::Serialize)
/// as options: each submits its value and shows its label.
///
/// ```
/// use filament::HasLabel;
///
/// #[derive(Clone, Copy, serde::Serialize, serde::Deserialize)]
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
/// ```
pub trait HasLabel {
    /// The label the user sees for the value.
    fn label(&self) -> String;
}
