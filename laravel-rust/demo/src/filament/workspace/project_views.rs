//! The "Browser views" page. Its React component, `resources/js/filament/project-views.tsx`,
//! builds an infolist, a table and two pickers in the browser and reads their records from
//! the `projects` data source and the standalone `countries` source.

use filament::forms::SelectOption;
use filament::resources::filters::SelectFilter;
use filament::resources::{DataSource, DataSourceOptions, Record, RecordList};
use filament::schemas::CustomComponent;
use filament::tables::Direction;
use filament::{Attribute, Attributes, Context, Page};
use laravel::{Enum, lang};
use serde_json::json;

use crate::models::{Organization, Project};

/// Classic's project labels, by value.
const LABELS: [(&str, &str); 8] = [
    ("bug", "Bug"),
    ("feature", "Feature"),
    ("enhancement", "Enhancement"),
    ("documentation", "Documentation"),
    ("design", "Design"),
    ("testing", "Testing"),
    ("refactor", "Refactor"),
    ("urgent", "Urgent"),
];

/// The project values the `projects` data source offers.
#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum ProjectAttribute {
    Name,
    CreatedAt,
    Labels,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Project::name)
                .label("Project")
                .sortable(true),
            Self::CreatedAt => Attribute::new(Project::created_at)
                .label("Created")
                .sortable(true),
            Self::Labels => Attribute::new(Project::labels)
                .label(|_: Context| async { Ok(lang::get!("Labels")) })
                .options(|_: Context| async {
                    Ok(LABELS
                        .into_iter()
                        .map(|(value, label)| SelectOption::new(value, lang::get!(label)))
                        .collect())
                }),
        }
    }
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum CountryAttribute {
    Name,
    Region,
}

impl Attributes for CountryAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new("name").sortable(true),
            Self::Region => Attribute::new("region"),
        }
    }
}

const COUNTRIES: [(&str, &str, &str); 6] = [
    ("fr", "France", "Europe"),
    ("it", "Italy", "Europe"),
    ("jp", "Japan", "Asia"),
    ("kr", "South Korea", "Asia"),
    ("ca", "Canada", "Americas"),
    ("br", "Brazil", "Americas"),
];

/// Gives the browser the data sources its views read, never their schemas.
pub fn page() -> Page {
    Page::new("views")
        .title("Browser views")
        .content([CustomComponent::new(
            "project-views",
            |context: Context| async move {
                let tenant = context.tenant::<Organization>()?;
                Ok(json!({
                    "projects": format!("/workspace/{}/_data/projects", tenant.slug),
                    "countries": "/_data/countries",
                }))
            },
        )])
}

/// The standalone `countries` source the launch country picker reads.
pub fn countries() -> DataSource {
    DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("name")
        .list(
            RecordList::new()
                .filters([SelectFilter::new("region").options([
                    ("Europe", "Europe"),
                    ("Asia", "Asia"),
                    ("Americas", "Americas"),
                ])])
                .searchable(["name"])
                .split_search_terms(false)
                .default_sort("name")
                .paginated([5]),
        )
        .records(|_, options: DataSourceOptions| async move {
            let mut countries: Vec<_> = COUNTRIES
                .into_iter()
                .filter(|(key, name, region)| {
                    options
                        .list
                        .filters
                        .get("region")
                        .is_none_or(|filter| *filter == *region)
                        && options
                            .list
                            .search
                            .as_ref()
                            .or(options.search.as_ref())
                            .is_none_or(|search| {
                                name.to_lowercase().contains(&search.to_lowercase())
                            })
                        && options
                            .keys
                            .as_ref()
                            .is_none_or(|keys| keys.iter().any(|item| item == key))
                })
                .collect();
            countries.sort_by_key(|(_, name, _)| *name);
            if options.list.direction == Direction::Desc {
                countries.reverse();
            }
            Ok(countries
                .into_iter()
                .map(|(key, name, region)| {
                    Record::new(
                        key.to_owned(),
                        [("name", json!(name)), ("region", json!(region))],
                    )
                })
                .collect::<Vec<_>>())
        })
}
