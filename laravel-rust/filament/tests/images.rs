//! Image settings, typed dimensions, expressions and local repeater templates.

use crate::common;

use filament::expression::{state, when};
use filament::forms::{Checkbox, Form, Repeater, TextInput};
use filament::schemas::{Image, Section};
use filament::{Alignment, Context};
use laravel::testing::prelude::*;

#[laravel::test]
async fn image_settings_replace_callbacks_and_restore_defaults() {
    let image = Image::new("old", "old")
        .url(|_: Context| async { panic!("replaced URL callback") })
        .url("/image.png")
        .alt(|_: Context| async { panic!("replaced alt callback") })
        .alt("")
        .image_size(|_: Context| async { panic!("replaced dimension callback") })
        .without_image_width()
        .without_image_height()
        .tooltip(|_: Context| async { panic!("replaced tooltip callback") })
        .without_tooltip()
        .circular(|_: Context| async { panic!("replaced circular callback") })
        .circular(false)
        .alignment(|_: Context| async { panic!("replaced alignment callback") })
        .align_right()
        .align_start();
    let app = common::form_app(
        Form::new("settings").schema([
            image.clone(),
            image
                .clone()
                .image_size(48)
                .image_width("50%")
                .align_left()
                .align_center(),
            image
                .image_width("50%")
                .image_height("auto")
                .image_size(64)
                .align_end(),
        ]),
    );

    app.get(common::PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props",
            json!({
                "url": "/image.png", "alt": "", "imageWidth": null,
                "imageHeight": "8rem", "alignment": "start", "tooltip": null,
                "circular": false,
            }),
        )
        .equals("page.schema.0.schema.1.props.imageWidth", "50%")
        .equals("page.schema.0.schema.1.props.imageHeight", 48)
        .equals("page.schema.0.schema.1.props.alignment", "center")
        .equals("page.schema.0.schema.2.props.imageWidth", 64)
        .equals("page.schema.0.schema.2.props.imageHeight", 64)
        .equals("page.schema.0.schema.2.props.alignment", "end");
}

#[laravel::test]
async fn typed_image_dimensions_and_expressions_resolve_in_their_nested_scope() {
    let app = common::form_app(
        Form::new("settings").schema([Section::new("Office").state_path("office").schema((
            Checkbox::new("compact").default(true),
            Image::new("old", "old")
                .url(when(state("compact").is(true), "/small.png", "/large.png"))
                .alt(when(
                    state("compact").is(true),
                    "Small office",
                    "Large office",
                ))
                .image_size(|_: Context| async { Ok("auto".into()) })
                .image_width(when(state("compact").is(true), 48_u32, 96_u32))
                .alignment(when(
                    state("compact").is(true),
                    Alignment::End,
                    Alignment::Start,
                ))
                .tooltip(when(state("compact").is(true), "Compact", "Full"))
                .circular(state("compact").is(true)),
            Image::new("/office.png", "Office")
                .image_width(when(state("compact").is(true), "50%", "100%"))
                .image_height(|context: Context| async move {
                    Ok(if context.get("compact") == true {
                        48_u32.into()
                    } else {
                        96_u32.into()
                    })
                }),
        ))]),
    );

    app.get(common::PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.1.props",
            json!({
                "url": "/small.png", "alt": "Small office", "imageWidth": 48,
                "imageHeight": "auto", "alignment": "end", "tooltip": "Compact",
                "circular": true,
            }),
        )
        .equals(
            "page.schema.0.schema.0.schema.1.expressions.imageWidth",
            json!({
                "if": [
                    { "eq": [{ "state": "office.compact" }, { "value": true }] },
                    { "value": 48 },
                    { "value": 96 },
                ],
            }),
        )
        .equals(
            "page.schema.0.schema.0.schema.1.expressions.circular",
            json!({
                "eq": [{ "state": "office.compact" }, { "value": true }],
            }),
        )
        .equals("page.schema.0.schema.0.schema.2.props.imageWidth", "50%")
        .equals("page.schema.0.schema.0.schema.2.props.imageHeight", 48);
}

#[laravel::test]
async fn image_expressions_allow_local_repeater_creation_but_callbacks_do_not() {
    let app = common::form_app(Form::new("settings").schema((
        Repeater::new("offices").default_items(0).schema((
            TextInput::new("title"),
            Image::new("/image.png", "Office").image_size(when(
                state("title").is_filled(),
                120_u32,
                48_u32,
            )),
        )),
        Repeater::new("server").default_items(0).schema([Image::new(
            |_: Context| async { panic!("template callback") },
            "Office",
        )]),
    )));

    app.get(common::PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.props.localItems.fields.offices.mode", "create")
        .equals("page.schema.0.props.localItems.fields.server.mode", "existing")
        .equals("page.schema.0.props.localItems.schema.0.schema.0.schema.1.props.imageHeight", 48)
        .equals("page.schema.0.props.localItems.schema.0.schema.0.schema.1.expressions.imageWidth.if.0.filled.state", "offices.__fi__.title");
}
