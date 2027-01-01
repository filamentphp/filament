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

#[laravel::test]
async fn the_projects_table_shows_leads_and_contributors_through_temporary_urls(app: Application) {
    let admin = common::as_admin(&app).await;
    let response = admin.get("/admin/tables").await;
    let page = response.assert_inertia();
    let table = &page.page().props["page"]["schema"][1]["props"];
    let cell = |name: &str| {
        let columns = table["columns"].as_array().expect("columns");
        let index = columns
            .iter()
            .position(|column| column["name"] == name)
            .expect("column");
        &table["records"][0]["cells"][index]["props"]
    };
    let lead = &cell("lead")["items"][0];
    let contributors = cell("contributors");
    let alts: Vec<_> = contributors["items"]
        .as_array()
        .expect("items")
        .iter()
        .map(|item| &item["alt"])
        .collect();

    assert_eq!(lead["alt"], "Ada Brooks");
    assert_eq!(lead["tooltip"], "Ada Brooks");
    assert_eq!(alts, ["Lin Chen", "Sam Rivera", "Noor Haddad"]);
    assert_eq!(contributors["circular"], true);
    assert_eq!(contributors["stacked"], true);
    assert_eq!(contributors["limitedRemainingCount"], 2);
    assert_eq!(
        contributors["limitedRemainingTextTooltip"],
        "Eli Kovacs, Mia Okafor"
    );
    let src = lead["src"].as_str().expect("signed URL");
    let path = &src[src.find("/demo-images/").expect("mount")..];
    assert!(
        path.starts_with("/demo-images/team/ada.svg?expires="),
        "{path}"
    );
    app.get(path).await.assert_ok();
}
