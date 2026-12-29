use filament::expression::{state, when};
use filament::forms::{Checkbox, Form};
use filament::infolists::IconEntry;
use filament::schemas::{Icon, Section};
use filament::{Color, Context, Heroicon, IconSize, Page, Schema};
use serde_json::json;

pub fn page() -> Page {
    let approved = state("approved").is_true();

    Page::new("icons").title("Icons").content((
        Section::new("Icon sizes")
            .description("From extra small to double extra large, with medium as the default.")
            .schema(Schema::start(
                [
                    IconSize::ExtraSmall,
                    IconSize::Small,
                    IconSize::Medium,
                    IconSize::Large,
                    IconSize::ExtraLarge,
                    IconSize::TwoExtraLarge,
                ]
                .map(|size| Icon::new(Heroicon::Star).size(size)),
            )),
        Section::new("Release checks")
            .description("Hover over an icon or use Tab to check the result.")
            .schema(Schema::start((
                Icon::new(Heroicon::CheckCircle)
                    .color(Color::Success)
                    .size(IconSize::Large)
                    .extra_attributes([("aria-label", "Tests passed")])
                    .tooltip("All 24 tests passed"),
                Icon::new(Heroicon::ExclamationTriangle)
                    .color(Color::Warning)
                    .size(IconSize::Large)
                    .tooltip("Release notes missing"),
                Icon::new(Heroicon::XCircle)
                    .color(Color::Danger)
                    .size(IconSize::Large)
                    .tooltip("Deployment blocked"),
            ))),
        Section::new("Order status").columns(4).schema([
            IconEntry::new("paid").state(true).boolean(true),
            IconEntry::new("shipped").state(false).boolean(true),
            IconEntry::new("delivered")
                .boolean(true)
                .placeholder("Not checked"),
            IconEntry::new("checks")
                .state(json!([true, false, true]))
                .true_icon(Heroicon::CheckBadge)
                .false_icon(Heroicon::Clock)
                .false_color(Color::Warning)
                .tooltip(|context: Context| async move {
                    let passed = context.entry_state() == true;
                    Ok(if passed { "Passed" } else { "Pending" }.to_owned())
                }),
        ]),
        Section::new("Review status")
            .description("Approve the changes to update the icon and its tooltip.")
            .schema([Form::new("review")
                .submit_action(false)
                .schema(Schema::start((
                    Checkbox::new("approved").label("Approve changes"),
                    Icon::new(when(
                        approved.clone(),
                        Heroicon::CheckCircle,
                        Heroicon::Clock,
                    ))
                    .color(when(approved.clone(), Color::Success, Color::Indigo))
                    .size(IconSize::Large)
                    .tooltip(when(approved, "Approved", "Awaiting review")),
                )))]),
    ))
}
