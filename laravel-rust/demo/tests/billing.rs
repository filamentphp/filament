mod common;

use acme_billing::Invoice;
use app::models::User;
use app::seeders;
use filament::testing::acting_as;
use laravel::testing::prelude::*;
use serde_json::Value;

fn create(amount: &str) -> Value {
    json!({
        "component": "headerActions.create",
        "method": "applySurface",
        "arguments": {
            "surface": "modal",
            "key": "modal",
            "request": {
                "component": "form",
                "method": "submit",
                "state": { "customer": "Northwind", "amount": amount },
                "arguments": {},
            },
        },
    })
}

#[laravel::test]
async fn the_admin_panel_adds_invoices_in_its_currency_without_replacing_its_own_pages(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let admin = common::as_admin(&app).await;

    let response = admin.get("/admin/invoices").await;
    let page = response.assert_ok().assert_inertia();
    let labels: Vec<&Value> = page
        .prop("panel.navigation.0.items")
        .and_then(Value::as_array)
        .expect("navigation items")
        .iter()
        .map(|item| &item["label"])
        .collect();
    for label in ["Dashboard", "Projects", "Invoices"] {
        assert!(labels.contains(&&json!(label)), "no {label} in {labels:?}");
    }
    let cells: Vec<&Value> = page
        .prop("page.schema.0.props.records.0.cells")
        .and_then(Value::as_array)
        .expect("cells")
        .iter()
        .map(|cell| &cell["props"]["state"])
        .collect();
    assert_eq!(cells, [&json!("Contoso"), &json!("45.50"), &json!("GBP")]);

    admin
        .post("/admin/invoices")
        .json(json!({
            "component": "headerActions.create",
            "method": "prepareSurface",
            "arguments": { "surface": "modal" },
        }))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.schema.1.type", "acme-amount-input")
        .assert_json_path("result.schema.0.schema.1.props.currency", "GBP");

    admin
        .post("/admin/invoices")
        .json(create("12.5x"))
        .await
        .assert_ok()
        .assert_json_path(
            "result.errors.amount",
            "The amount field format is invalid.",
        );
    admin
        .post("/admin/invoices")
        .json(create("1200.5"))
        .await
        .assert_ok()
        .assert_json_path("result.actionSuccess.redirectUrl", "/admin/invoices");

    let invoice = Invoice::query()
        .filter(Invoice::customer.eq("Northwind"))
        .sole()
        .await?;
    assert_eq!(
        (invoice.amount, invoice.currency.as_str()),
        (120_050, "GBP")
    );
    Ok(())
}

#[laravel::test]
async fn the_other_panels_have_no_invoices(app: Application) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let user = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let admin = acting_as(&app, &user);

    admin.get("/app/invoices").await.assert_not_found();
    admin
        .get("/workspace/north/projects/list")
        .await
        .assert_ok();
    admin
        .get("/workspace/north/invoices")
        .await
        .assert_not_found();
    Ok(())
}
