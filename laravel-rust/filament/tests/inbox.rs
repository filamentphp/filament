//! Application sources share an inbox key space.

use crate::common;

use filament::props::Prop;
use filament::schemas::{Inbox, InboxItem};
use filament::{Page, Panel};
use laravel::testing::prelude::*;

#[laravel::test]
async fn sources_must_supply_distinct_non_blank_keys_without_dots() {
    for key in ["", " ", "call.1", "call-1"] {
        let inbox = Inbox::new().sources([
            Prop::from(|_| async { Ok(vec![InboxItem::new("call-1")]) }),
            Prop::from(move |_| async move { Ok(vec![InboxItem::new(key)]) }),
        ]);
        let app = common::app([Panel::new("admin").pages([Page::new("inbox").content([inbox])])]);
        app.get("/admin/inbox").await.assert_server_error();
    }
}
