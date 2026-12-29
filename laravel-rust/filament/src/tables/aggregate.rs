#[cfg(feature = "database")]
use laravel::model::{Column as ModelColumn, Model, Numeric, Ordered, Relation};

#[cfg(feature = "database")]
use super::Column;
#[cfg(feature = "database")]
use crate::resources::Aggregate;

#[cfg(feature = "database")]
macro_rules! aggregates {
    ($($method:ident $load:ident $bound:ident),+) => {
        #[expect(
            clippy::disallowed_methods,
            reason = "Aggregate::new applies the verified tenant scope to every eager query"
        )]
        impl<A> Column<A> {
            /// Removes the aggregate and restores the column's ordinary binding.
            #[must_use]
            pub fn without_aggregate(mut self) -> Self {
                self.cell.aggregate = None;
                self
            }

            /// Counts the related records without loading them.
            #[must_use]
            pub fn counts<M: Model>(mut self, relation: impl Relation<M>) -> Self {
                self.cell.set_aggregate(Aggregate::new(relation, "count", |query, eager| query.with_count(eager)));
                self
            }

            /// Checks for related records without loading them.
            #[must_use]
            pub fn exists<M: Model>(mut self, relation: impl Relation<M>) -> Self {
                self.cell.set_aggregate(Aggregate::new(relation, "exists", |query, eager| query.with_exists(eager)));
                self
            }

            $(
                #[doc = concat!("Computes `", stringify!($method), "` over a related column without loading the records.")]
                #[must_use]
                pub fn $method<M: Model, N: Model, T: $bound + 'static>(mut self, relation: impl Relation<M, Related=N>, column: ModelColumn<N, T>) -> Self {
                    self.cell.set_aggregate(Aggregate::new(relation, &format!("{}_{}", stringify!($method), column.name()), move |query, eager| query.$load(eager, column)));
                    self
                }
            )+
        }
    };
}

#[cfg(feature = "database")]
aggregates!(sum with_sum Numeric, avg with_avg Numeric, min with_min Ordered, max with_max Ordered);

#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! column_database_builders {
    ($type:ident) => {
        $crate::column_database_builders!(@impl $type, sum Numeric, avg Numeric, min Ordered, max Ordered);
    };
    (@impl $type:ident, $($method:ident $bound:ident),+) => {
        impl<A> $type<A> {
            /// Orders the filtered model query when the column is selected, keeping its condition.
            #[must_use]
            pub fn sortable_query<M: $crate::__private::laravel::model::Model>(
                mut self,
                order: impl Fn(&A, $crate::__private::laravel::db::Builder<M>, $crate::tables::Direction)
                    -> $crate::__private::laravel::db::Builder<M> + Send + Sync + 'static,
            ) -> Self {
                self.column = self.column.sortable_query(order);
                self
            }

            /// Matches this column with a custom query for each search word.
            #[must_use]
            pub fn searchable_query<M: $crate::__private::laravel::model::Model>(
                mut self,
                modify: impl Fn(&A, $crate::__private::laravel::db::Builder<M>, &str)
                    -> $crate::__private::laravel::db::Builder<M> + Send + Sync + 'static,
            ) -> Self {
                self.column = self.column.searchable_query(modify);
                self
            }

            /// Removes the aggregate and restores the column's ordinary binding.
            #[must_use]
            pub fn without_aggregate(mut self) -> Self {
                self.column = self.column.without_aggregate();
                self
            }

            /// Counts related records.
            #[must_use]
            pub fn counts<M: $crate::__private::laravel::model::Model>(mut self, relation: impl $crate::__private::laravel::model::Relation<M>) -> Self {
                self.column = self.column.counts(relation);
                self
            }

            /// Checks for related records.
            #[must_use]
            pub fn exists<M: $crate::__private::laravel::model::Model>(mut self, relation: impl $crate::__private::laravel::model::Relation<M>) -> Self {
                self.column = self.column.exists(relation);
                self
            }

            $(
                #[doc = concat!("Computes `", stringify!($method), "` over a related column.")]
                #[must_use]
                pub fn $method<M, N, T>(mut self, relation: impl $crate::__private::laravel::model::Relation<M, Related=N>, column: $crate::__private::laravel::model::Column<N, T>) -> Self
                where M: $crate::__private::laravel::model::Model, N: $crate::__private::laravel::model::Model, T: $crate::__private::laravel::model::$bound + 'static {
                    self.column = self.column.$method(relation, column);
                    self
                }
            )+
        }
    };
}

#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! column_database_builders {
    ($type:ident) => {};
}
