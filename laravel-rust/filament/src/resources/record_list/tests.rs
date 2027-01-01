#![expect(
    clippy::disallowed_methods,
    reason = "the model fixture's generated methods are never called on a panel request"
)]

use laravel::model::model;
use serde_json::json;

use crate::Context;
use crate::resources::filters::{BaseFilter, SelectFilter, TextFilter};
use crate::resources::{Api, Attribute, InvalidSelection, RecordList, Resource};
use crate::tables::Direction;

#[model]
struct Project {
    id: u64,
    name: String,
    status: String,
    rating: f32,
    estimate: Option<f32>,
}

#[laravel::test]
async fn typed_filters_reject_numbers_that_round_to_zero_or_infinity() -> laravel::Result<()> {
    // tenantquery:allow query: An unregistered resource reads no tenant-owned records.
    let projects = Resource::new(Project::query)
        .attributes([
            Attribute::new(Project::rating),
            Attribute::new(Project::estimate),
        ])
        .list(RecordList::new().filters([
            TextFilter::new(Project::rating),
            TextFilter::new(Project::estimate),
        ]));
    let context = Context::current();
    for name in ["rating", "estimate"] {
        for value in [json!("1e-100"), json!(1e-100), json!("1e50"), json!(1e50)] {
            let query = projects.paginate(&()).filter(name, value);
            let (mut list, fields) = query.selection(&query.layers()?, None)?;
            query.resolve_filter_input(&mut list, &context).await?;
            // tenantquery:allow query: Build filters on an unexecuted query.
            let Err(error) = query.query(&context, Project::query(), &mut list, &fields) else {
                panic!("out-of-range filter for {name} was accepted")
            };
            assert!(error.downcast_ref::<InvalidSelection>().is_some());
        }
        let query = projects.paginate(&()).filter(name, "0.0e-100");
        let (mut list, fields) = query.selection(&query.layers()?, None)?;
        query.resolve_filter_input(&mut list, &context).await?;
        // tenantquery:allow query: Build filters on an unexecuted query.
        let _ = query.query(&context, Project::query(), &mut list, &fields)?;
    }
    Ok(())
}

#[test]
fn an_api_cap_removes_sort_and_filter_targets_only_after_validating_the_list() -> laravel::Result<()>
{
    // tenantquery:allow query: An unregistered resource reads no tenant-owned records.
    let projects = Resource::new(Project::query)
        .attributes([
            Attribute::new(Project::name).sortable(true),
            Attribute::new(Project::status),
        ])
        .list(
            RecordList::new()
                .filters([TextFilter::new("title").attribute(Project::name)])
                .default_sort(Project::name)
                .default_sort_direction(Direction::Desc),
        );
    let api = Api::new().only([Project::status]);
    let query = projects.paginate(&()).narrowed_by(&api.reads);
    let (list, fields) = query.selection(&query.layers()?, Some(&|_| true))?;
    assert_eq!(fields.len(), 1);
    assert_eq!(fields[0].column.field, "status");
    assert!(list.filters.is_empty());
    assert!(list.sortable.is_empty());
    assert!(list.sort.is_none());
    assert!(matches!(list.direction, Direction::Asc));

    let projects = projects.list(
        RecordList::new()
            .only([Project::status])
            .default_sort(Project::name),
    );
    let query = projects.paginate(&()).narrowed_by(&api.reads);
    let Err(error) = query.selection(&query.layers()?, None) else {
        panic!("an invalid list default must not fall back to the key")
    };
    assert!(error.downcast_ref::<InvalidSelection>().is_none());

    let api = Api::new().default_list(RecordList::new().only([Project::name]));
    let query = projects
        .paginate(&())
        .narrowed_by(&api.reads)
        .sort(Project::name);
    let Err(error) = query.selection(&query.layers()?, None) else {
        panic!("the route cannot make an invalid inherited default valid")
    };
    assert!(error.downcast_ref::<InvalidSelection>().is_none());
    Ok(())
}

#[test]
fn an_api_list_needs_compatible_page_sizes_and_a_permitted_default() -> laravel::Result<()> {
    // tenantquery:allow query: An unregistered resource reads no tenant-owned records.
    let projects = Resource::new(Project::query)
        .attributes([Attribute::new(Project::name)])
        .table(|table| table.paginated([5, 10]).default_pagination_page_option(5));
    let api = Api::new().default_list(RecordList::new().paginated([25, 50]));
    let query = projects.paginate(&()).narrowed_by(&api.reads).per_page(25);
    assert_eq!(query.selection(&query.layers()?, None)?.0.size, 25);

    let api = api.default_list(
        RecordList::new()
            .paginated([25, 50])
            .default_pagination_page_option(50),
    );
    let query = projects.paginate(&()).narrowed_by(&api.reads);
    assert_eq!(query.selection(&query.layers()?, None)?.0.size, 50);
    let query = projects.paginate(&());
    assert_eq!(query.selection(&query.layers()?, None)?.0.size, 5);

    let projects = projects.list(RecordList::new().paginated([5, 10]));
    let query = projects.paginate(&()).narrowed_by(&api.reads);
    assert!(query.selection(&query.layers()?, None).is_err());
    Ok(())
}

#[test]
fn inherited_filters_keep_their_native_keys_and_bindings_on_named_routes() -> laravel::Result<()> {
    // tenantquery:allow query: An unregistered resource reads no tenant-owned records.
    let projects = Resource::new(Project::query)
        .attributes([Attribute::new(Project::id), Attribute::new(Project::status)])
        .list(
            RecordList::new().filters((
                SelectFilter::new("key")
                    .attribute(Project::id)
                    .options([(7, "Seven")]),
                SelectFilter::new(Project::status).options([("open", "Open")]),
                TextFilter::new("code").attribute("status"),
                SelectFilter::new("tier")
                    .attribute("status")
                    .options([(7, "Seven")]),
            )),
        )
        .lists([("active", RecordList::new())]);
    let api = Api::new().modify_list_using("active", |(), list| {
        list.filters((
            SelectFilter::new("key")
                .attribute("id")
                .options([("7", "Seven"), ("8", "Eight")]),
            TextFilter::new("status"),
            SelectFilter::new("code")
                .attribute("status")
                .options([(7, "Seven")]),
            TextFilter::new("tier").attribute(Project::status),
        ))
    });
    let query = projects
        .paginate(&())
        .list("active")
        .narrowed_by(&api.reads);
    let (list, fields) = query.selection(&query.layers()?, None)?;
    let mut filters: Vec<_> = list
        .filters
        .into_iter()
        .map(|filter| match filter {
            BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => filter,
            BaseFilter::Filter(_) | BaseFilter::QueryBuilder(_) | BaseFilter::Ternary(_) => {
                panic!("expected a comparison")
            }
        })
        .collect();
    assert_eq!(filters[0].value(&(), &json!("7"))?, Some(&json!(7)));
    assert!(filters[0].bind(&(), fields[0].column, &json!("8")).is_err());
    assert!(filters[1].binding(fields[1].column).is_some());
    assert!(
        filters[1]
            .bind(&(), fields[1].column, &json!("closed"))
            .is_err()
    );
    assert_eq!(filters[2].value(&(), &json!("7"))?, Some(&json!("7")));
    assert!(filters[2].bind(&(), fields[1].column, &json!("8")).is_err());
    filters[3].bind(&(), fields[1].column, &json!("7"))?;
    Ok(())
}
