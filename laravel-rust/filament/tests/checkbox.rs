//! Boolean form fields.

use crate::common;

use filament::forms::Checkbox;
use laravel::testing::prelude::*;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn checkboxes_fill_and_submit_booleans_and_reject_non_boolean_values() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([
        Checkbox::new("updates").required(true),
        Checkbox::new("reminders").default(true),
    ]));

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({"updates": false, "reminders": true}),
    );
    for value in [json!(null), json!("yes"), json!([])] {
        app.post(METHODS)
            .json(common::submit(json!({"updates": value})))
            .await
            .assert_errors(&["updates"]);
    }
    let state = json!({"updates": false, "reminders": true});
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(state));
}
