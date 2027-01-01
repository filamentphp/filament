use std::collections::BTreeSet;

use laravel::view;
use laravel::view::minijinja::value::Kwargs;
use laravel::view::minijinja::{Error, ErrorKind, State, Value};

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

    let filament = state.lookup("filament");
    let theme_mode = match &filament {
        Some(filament) => theme_mode_script(&filament.get_attr("theme_mode")?)?,
        None => String::new(),
    };

    let mut entries = if let Some(filament) = filament {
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
        "{theme_mode}{}{}",
        view::vite_react_refresh().into_string(),
        view::vite(entries).into_string(),
    )))
}

/// Applies the panel's appearance before the first paint, and again when the operating
/// system's appearance changes.
fn theme_mode_script(theme_mode: &Value) -> Result<String, Error> {
    if theme_mode.is_undefined() || theme_mode.is_none() {
        return Ok(String::new());
    }
    let configuration = serde_json::to_string(theme_mode)
        .map_err(|error| Error::new(ErrorKind::InvalidOperation, error.to_string()))?
        .replace('<', "\\u003C")
        .replace('>', "\\u003E")
        .replace('&', "\\u0026");
    let nonce = view::csp_nonce().map_or_else(String::new, |nonce| {
        format!(r#" nonce="{}""#, html_escape(&nonce))
    });
    Ok(format!(
        r"<script{nonce}>
    (({{ panel, mode, switcher }}) => {{
        const key = 'filament:theme:' + JSON.stringify([panel])
        const query = matchMedia('(prefers-color-scheme: dark)')
        const apply = () => {{
            let current = mode
            if (switcher) {{
                try {{
                    const stored = localStorage.getItem(key)
                    if (['light', 'dark', 'system'].includes(stored)) current = stored
                }} catch {{}}
            }}
            document.documentElement.classList.toggle('dark', current === 'dark' || (current === 'system' && query.matches))
        }}
        apply()
        query.addEventListener('change', apply)
    }})({configuration})
</script>
"
    ))
}

fn html_escape(value: &str) -> String {
    value
        .replace('&', "&amp;")
        .replace('"', "&quot;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}
