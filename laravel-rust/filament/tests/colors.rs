//! Typed colors and their names in expressions.

use std::panic;

use filament::Color;
use serde_json::json;

#[test]
fn semantic_tailwind_and_custom_names_round_trip_through_json() {
    for (color, name) in [
        (Color::default(), "gray"),
        (Color::Primary, "primary"),
        (Color::Success, "success"),
        (Color::Info, "info"),
        (Color::Warning, "warning"),
        (Color::Danger, "danger"),
        (Color::Red, "red"),
        (Color::Orange, "orange"),
        (Color::Amber, "amber"),
        (Color::Yellow, "yellow"),
        (Color::Lime, "lime"),
        (Color::Green, "green"),
        (Color::Emerald, "emerald"),
        (Color::Teal, "teal"),
        (Color::Cyan, "cyan"),
        (Color::Sky, "sky"),
        (Color::Blue, "blue"),
        (Color::Indigo, "indigo"),
        (Color::Violet, "violet"),
        (Color::Purple, "purple"),
        (Color::Fuchsia, "fuchsia"),
        (Color::Pink, "pink"),
        (Color::Rose, "rose"),
        (Color::Slate, "slate"),
        (Color::Zinc, "zinc"),
        (Color::Neutral, "neutral"),
        (Color::Stone, "stone"),
        (Color::named("company-2"), "company-2"),
    ] {
        assert_eq!(Color::named(name), color);
        assert_eq!(json!(color), name);
        assert_eq!(serde_json::from_value::<Color>(json!(name)).unwrap(), color);
    }
}

#[test]
fn malformed_color_names_are_rejected_on_construction_and_deserialization() {
    for name in ["", "Navy", "1navy", "navy blue", "bad; color:red", "navy\n"] {
        assert!(panic::catch_unwind(|| Color::named(name)).is_err());
        assert!(serde_json::from_value::<Color>(json!(name)).is_err());
    }
}
