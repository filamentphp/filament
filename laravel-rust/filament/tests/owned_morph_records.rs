//! Owned records saved through morph-one and morph-many relationships.
#![cfg(feature = "database")]

use crate::common;

use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Operation};
use filament::schemas::{Component, Section};
use filament::{Page, Panel, Subject};
use laravel::Application;
use laravel::db;
use laravel::model::{Model, MorphMany, MorphOne, MorphTo, MorphType, model, morph};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

db::migrations!(fn migrations = "tests/fixtures/owned_morph_records");

#[model]
struct Order {
    id: u64,
    title: String,
    #[morph_one(Address::addressable)]
    address: MorphOne<Option<Address>>,
    #[morph_many(Contact::contactable)]
    contacts: MorphMany<Contact>,
}

#[model]
struct Supplier {
    id: u64,
    name: String,
}

#[morph]
enum Addressable {
    Order(Order),
    Supplier(Supplier),
}

#[morph]
enum Contactable {
    Order(Order),
    Supplier(Supplier),
}

#[model]
struct Address {
    id: u64,
    addressable_type: MorphType<Addressable>,
    addressable_id: u64,
    street: String,
    #[morph_to]
    addressable: MorphTo<Addressable>,
}

#[model]
struct Contact {
    id: u64,
    contactable_type: MorphType<Contactable>,
    contactable_id: u64,
    name: String,
    position: i64,
    #[morph_to]
    contactable: MorphTo<Contactable>,
}

fn policy<N: Model>(denied: Option<Operation>) -> ModelPersistence<N> {
    ModelPersistence::new().authorize_using(move |_, operation| async move {
        if Some(operation) == denied {
            return Err(laravel::abort(403));
        }
        Ok(())
    })
}

fn app(editing: bool, components: impl IntoIterator<Item = Component>) -> Application {
    let form = Form::new("settings")
        .protect_against_conflicts(true)
        .persistence(ModelPersistence::<Order>::new().authorize_using(|_, _| async { Ok(()) }))
        .schema(
            [Component::from(TextInput::new(Order::title))]
                .into_iter()
                .chain(components)
                .collect::<Vec<_>>(),
        );
    let form = if editing {
        form.subject(
            Subject::of::<Order>()
                .resolve_using(|_| async { Order::query().first_or_fail().await }),
        )
    } else {
        form
    };
    common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each shared case seeds both parents, submits and checks every row"
)]
async fn owned_morph_records_follow_the_shared_cases() -> laravel::Result<()> {
    let cases: Vec<Value> = serde_json::from_str(include_str!(
        "../../../conformance/owned-morph-records.json"
    ))?;
    for case in cases {
        let editing = case["order"] != false;
        let denied = match case["case"].as_str().unwrap() {
            "deny-create" => Some(Operation::Create),
            "deny-update" => Some(Operation::Update),
            "deny-delete" => Some(Operation::Delete),
            _ => None,
        };
        let app = app(
            editing,
            [
                Section::new("Address")
                    .relationship(Order::address)
                    .relationship_persistence(policy::<Address>(denied))
                    .relationship_condition(state("address.street").is_filled())
                    .schema(if case["submit"]["forgeParent"] == true {
                        vec![
                            TextInput::new(Address::street),
                            TextInput::new(Address::addressable_type),
                        ]
                    } else {
                        vec![TextInput::new(Address::street)]
                    })
                    .into(),
                Repeater::new("contacts")
                    .relationship(Order::contacts)
                    .relationship_persistence(policy::<Contact>(denied))
                    .order_column(Contact::position)
                    .schema(if case["submit"]["forgeParent"] == true {
                        vec![
                            TextInput::new(Contact::name),
                            TextInput::new(Contact::contactable_type),
                        ]
                    } else {
                        vec![TextInput::new(Contact::name)]
                    })
                    .into(),
            ],
        );
        app.scope(async || {
            let supplier = Supplier::create().name("Acme").await?;
            let supplier_address = Address::create()
                .street("Supplier Street")
                .addressable(&supplier)
                .await?;
            let supplier_contact = Contact::create()
                .name("Sam")
                .position(1)
                .contactable(&supplier)
                .await?;
            let mut contact_ids = vec![supplier_contact.id];
            let mut address_id = None;
            if editing {
                let order = Order::create().title("Original").await?;
                if let Some(street) = case["initial"]["address"].as_str() {
                    address_id = Some(order.address().create().street(street).await?.id);
                }
                let names = case["initial"]["contacts"].as_array().into_iter().flatten();
                for (position, name) in (1..).zip(names) {
                    let contact = order
                        .contacts()
                        .create()
                        .name(name.as_str().unwrap())
                        .position(position)
                        .await?;
                    contact_ids.push(contact.id);
                }
            }

            let initial = app
                .get(PAGE)
                .await
                .assert_ok()
                .assert_inertia()
                .prop("page.schema")
                .unwrap()[0]["props"]
                .clone();
            if let Some(street) = case["initial"]["address"].as_str() {
                assert_eq!(initial["state"]["address.street"], street, "{case}");
            }
            let submitted = &case["submit"];
            let mut input = json!({"title":"Changed"});
            if let Some(street) = submitted.get("address") {
                input["address.street"] = street.clone();
                if submitted["forgeParent"] == true {
                    input["address.addressable_type"] = json!("supplier");
                }
            }
            if let Some(contacts) = submitted["contacts"].as_array() {
                input["contacts"] = (0..contacts.len()).map(|index| index.to_string()).collect();
                for (index, contact) in contacts.iter().enumerate() {
                    if let Some(record) = contact.get("record") {
                        let index_in_fixture =
                            usize::try_from(record.as_u64().unwrap() - 1).unwrap();
                        input[format!("contacts.{index}._record")] =
                            json!(contact_ids[index_in_fixture]);
                    }
                    input[format!("contacts.{index}.name")] = contact["name"].clone();
                    if submitted["forgeParent"] == true {
                        input[format!("contacts.{index}.contactable_type")] = json!("supplier");
                    }
                }
            }
            let mut request = common::submit(input);
            if initial["editBaseline"].is_string() {
                request["editBaseline"] = initial["editBaseline"].clone();
            }
            let response = app.post(METHODS).json(request).await;
            let order = Order::query().first().await?;
            if let Some(status) = case["status"].as_u64() {
                response.assert_status(u16::try_from(status).unwrap());
                assert_eq!(
                    order.as_ref().map(|order| order.title.as_str()),
                    editing.then_some("Original"),
                    "{case}"
                );
            } else {
                response.assert_submitted();
                assert_eq!(order.as_ref().unwrap().title, "Changed", "{case}");
            }

            let addresses = Address::query().get().await?;
            assert_eq!(
                addresses
                    .iter()
                    .filter(|address| address.addressable_type.is::<Supplier>())
                    .map(|address| (address.id, address.street.as_str()))
                    .collect::<Vec<_>>(),
                [(supplier_address.id, "Supplier Street")],
                "{case}"
            );
            assert!(
                addresses
                    .iter()
                    .all(|address| address.addressable_type.is::<Supplier>()
                        || (address.addressable_type.is::<Order>()
                            && Some(address.addressable_id)
                                == order.as_ref().map(|order| order.id))),
                "{case}"
            );
            let contacts = Contact::query().get().await?;
            assert_eq!(
                contacts
                    .iter()
                    .filter(|contact| contact.contactable_type.is::<Supplier>())
                    .map(|contact| (contact.id, contact.name.as_str()))
                    .collect::<Vec<_>>(),
                [(supplier_contact.id, "Sam")],
                "{case}"
            );
            assert!(
                contacts
                    .iter()
                    .all(|contact| contact.contactable_type.is::<Supplier>()
                        || (contact.contactable_type.is::<Order>()
                            && Some(contact.contactable_id)
                                == order.as_ref().map(|order| order.id))),
                "{case}"
            );

            if let Some(expected) = case.get("address") {
                let address = match &order {
                    Some(order) => order.address().first().await?,
                    None => None,
                };
                assert_eq!(
                    address.as_ref().map(|address| address.street.as_str()),
                    expected.as_str(),
                    "{case}"
                );
                if case["addressRecord"].is_u64() {
                    assert_eq!(Some(address.unwrap().id), address_id, "{case}");
                }
            }
            if let Some(expected) = case.get("contacts") {
                let contacts = match &order {
                    Some(order) => {
                        order
                            .contacts()
                            .order_by(Contact::position.asc())
                            .get()
                            .await?
                    }
                    None => Vec::new(),
                };
                let names: Vec<&str> = contacts
                    .iter()
                    .map(|contact| contact.name.as_str())
                    .collect();
                assert_eq!(json!(names), *expected, "{case}");
            }
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn a_relationship_of_the_wrong_cardinality_names_the_supported_kinds() {
    for component in [
        Section::new("Contacts")
            .relationship(Order::contacts)
            .schema([TextInput::new(Contact::name)])
            .into(),
        Component::from(
            Repeater::new("address")
                .relationship(Order::address)
                .schema([TextInput::new(Address::street)]),
        ),
    ] {
        let error = app(true, [component])
            .boot()
            .await
            .expect_err("a relationship of the wrong cardinality")
            .to_string();
        assert!(
            error.contains(
                "a collection requires has_many or morph_many, and a layout requires has_one, morph_one, belongs_to or morph_to"
            ),
            "{error}"
        );
    }
}
