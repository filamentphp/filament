use laravel::model::model;

use crate::resources::filters::Filter;
use crate::resources::{InvalidSelection, RecordList, Resource};
use crate::tables::{Direction, Table, TextColumn};

#[model]
struct Project {
    id: u64,
    name: String,
    status: String,
}

#[test]
fn an_api_cap_removes_sort_and_filter_targets_only_after_validating_the_list() -> laravel::Result<()>
{
    let projects = Resource::new(Project::query).table(
        Table::new()
            .columns([
                TextColumn::new(Project::name).sortable(true),
                TextColumn::new(Project::status),
            ])
            .filters([Filter::new("title").attribute(Project::name)])
            .default_sort(Project::name)
            .default_sort_direction(Direction::Desc),
    );
    let only = [Project::status.into()];
    let query = projects.paginate(&()).for_api(Some(&only));
    let (list, fields) = query.selection(&query.layers()?, Some(&|_| true))?;
    assert_eq!(fields.len(), 1);
    assert_eq!(fields[0].column.field, "status");
    assert!(list.filters.is_empty());
    assert!(list.sortable.is_empty());
    assert!(list.sort.is_none());
    assert!(matches!(list.direction, Direction::Asc));

    let projects = projects.list(RecordList::new().only([Project::status]));
    let query = projects.paginate(&()).for_api(Some(&only));
    let Err(error) = query.selection(&query.layers()?, None) else {
        panic!("an invalid list default must not fall back to the key")
    };
    assert!(error.downcast_ref::<InvalidSelection>().is_none());
    Ok(())
}
