use std::time::Duration;

use filament::schemas::{Section, Stat};
use filament::{Color, Context, IconPosition, Page};

pub(super) fn page() -> Page {
    Page::new("stats")
        .register_navigation(false)
        .content([Section::new("Analytics")
            .description("This month")
            .contained(false)
            .columns(3)
            .schema((
                Stat::new("Revenue", 0)
                    .money("usd")
                    .icon("heroicon-o-banknotes")
                    .description("32k increase")
                    .description_icon("heroicon-m-arrow-trending-up")
                    .description_icon_position(IconPosition::Before)
                    .color(Color::Success)
                    .chart([7, 2, 10])
                    .extra_attributes([("data-stat", "revenue")]),
                Stat::new("Bounce rate", 21)
                    .suffix("%")
                    .chart([("Mon", Some(3)), ("Tue", None), ("Wed", Some(1))])
                    .chart_color(Color::Danger)
                    .url("/admin/reports")
                    .open_url_in_new_tab(true),
                Stat::new("Visits", ()),
                Stat::new("Orders", |_: Context| async { Ok(5) })
                    .numeric()
                    .placeholder("None")
                    .lazy_loaded(true)
                    .poll(Duration::from_secs(10)),
            ))])
}
