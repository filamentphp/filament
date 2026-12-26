use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Checkbox, Form};
use filament::schemas::{Callout, HeadingLevel, Section};
use filament::{Color, Heroicon, IconSize, Page};

pub fn page() -> Page {
    let reviewed = state("reviewed").is_true();

    Page::new("callouts").title("Callouts").content((
        Callout::new("Scheduled maintenance")
            .description("The workspace will be read-only on Sunday from 2 AM to 4 AM.")
            .info(),
        Callout::new("Your trial ends in 3 days")
            .key("trial")
            .description("Upgrade now to keep access to all premium features.")
            .warning()
            .actions([
                Action::new("upgrade")
                    .label("Upgrade to Pro")
                    .button()
                    .url("/admin/billing"),
                Action::new("comparePlans").url("/admin/billing"),
            ])
            .control_actions([Action::new("help")
                .icon(Heroicon::QuestionMarkCircle)
                .icon_button()
                .color(Color::Gray)
                .url("/admin/contact")]),
        Callout::new("Pro tip")
            .description("Press ? to see all keyboard shortcuts.")
            .color(Color::Indigo)
            .icon(Heroicon::OutlinedLightBulb)
            .icon_size(IconSize::Medium),
        Section::new("Publishing")
            .description("Review the content to update the callouts.")
            .schema([Form::new("publishing").submit_action(false).schema((
                Checkbox::new("reviewed").label("Content has been reviewed"),
                Callout::new(when(
                    reviewed.clone(),
                    "Ready to publish",
                    "Review required",
                ))
                .heading_level(HeadingLevel::H3)
                .status(when(reviewed.clone(), "success", "warning")),
                Callout::new("")
                    .description("Marked as reviewed.")
                    .success()
                    .without_color()
                    .visible(reviewed)
                    .extra_attributes([("role", "status")]),
            ))]),
    ))
}
