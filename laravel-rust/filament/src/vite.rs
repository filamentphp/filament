use std::collections::BTreeSet;

use laravel::view;
use laravel::view::minijinja::value::Kwargs;
use laravel::view::minijinja::{Error, State, Value};

#[expect(
    clippy::needless_pass_by_value,
    reason = "MiniJinja passes keyword arguments by value"
)]
pub(crate) fn render(
    state: &State<'_, '_>,
    entry_point: String,
    options: Kwargs,
) -> Result<Value, Error> {
    let app_styles: Option<Vec<String>> = options.get("app_styles")?;
    options.assert_all_used()?;

    let mut entries = if let Some(filament) = state.lookup("filament") {
        vec![
            filament.get_attr("theme")?.to_string(),
            entry_point,
            filament.get_attr("page")?.to_string(),
        ]
    } else {
        let mut entries = app_styles.unwrap_or_default();
        entries.push(entry_point);
        entries
    };

    let mut seen = BTreeSet::new();
    entries.retain(|entry| seen.insert(entry.clone()));

    Ok(Value::from_safe_string(format!(
        "{}{}",
        view::vite_react_refresh().into_string(),
        view::vite(entries).into_string(),
    )))
}
