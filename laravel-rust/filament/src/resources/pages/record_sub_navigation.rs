use crate::navigation::NavigationItem;
use crate::props::Prop;

/// A page name or a [`NavigationItem`] in a resource's
/// [`record_sub_navigation`](crate::resources::Resource::record_sub_navigation). Page names and
/// items convert into it, so a list of both converts each with `.into()`.
#[derive(Clone, Debug)]
pub struct RecordSubNavigationEntry(pub(crate) Entry);

#[derive(Clone, Debug)]
pub(crate) enum Entry {
    Page(String),
    Item(Box<NavigationItem>),
}

impl From<&str> for RecordSubNavigationEntry {
    fn from(name: &str) -> Self {
        Self(Entry::Page(name.to_owned()))
    }
}

impl From<String> for RecordSubNavigationEntry {
    fn from(name: String) -> Self {
        Self(Entry::Page(name))
    }
}

impl From<NavigationItem> for RecordSubNavigationEntry {
    fn from(item: NavigationItem) -> Self {
        Self(Entry::Item(Box::new(item)))
    }
}

impl<E: Into<RecordSubNavigationEntry>> From<Vec<E>> for Prop<Vec<RecordSubNavigationEntry>> {
    fn from(entries: Vec<E>) -> Self {
        Self::fixed(entries.into_iter().map(Into::into).collect())
    }
}

impl<E: Into<RecordSubNavigationEntry>, const N: usize> From<[E; N]>
    for Prop<Vec<RecordSubNavigationEntry>>
{
    fn from(entries: [E; N]) -> Self {
        Self::fixed(entries.into_iter().map(Into::into).collect())
    }
}
