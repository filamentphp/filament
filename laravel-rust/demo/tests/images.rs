mod common;

use laravel::testing::prelude::*;

#[laravel::test]
async fn the_office_photo_is_signed_and_the_missing_branch_photo_shows_the_default_image(
    app: Application,
) {
    let admin = common::as_admin(&app).await;
    let response = admin.get("/admin/images").await;
    let page = response.assert_inertia();
    let schema = &page.page().props["page"]["schema"][0]["schema"];
    let headquarters = schema[0]["props"]["items"][0]["src"]
        .as_str()
        .expect("signed URL");
    let path = &headquarters[headquarters.find("/demo-images/").expect("mount")..];

    assert!(
        path.starts_with("/demo-images/offices/london.svg?expires="),
        "{path}"
    );
    assert!(
        schema[1]["props"]["items"][0]["src"]
            .as_str()
            .is_some_and(|src| src.starts_with("data:image/svg+xml,"))
    );
    app.get(path)
        .await
        .assert_ok()
        .assert_header("content-type", "image/svg+xml");
    app.get("/demo-images/offices/london.svg")
        .await
        .assert_not_found();
}
