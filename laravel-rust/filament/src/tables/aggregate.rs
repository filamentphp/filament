#[cfg(feature = "database")]
use laravel::db::{Builder, Expr, IntoExpr, Row};
#[cfg(feature = "database")]
use laravel::model::{Column as ModelColumn, Model, Numeric, Ordered, Relation};

#[cfg(feature = "database")]
use super::Column;
#[cfg(feature = "database")]
use crate::Context;
#[cfg(feature = "database")]
use crate::resources::{Aggregate, AttributeName};

#[cfg(feature = "database")]
macro_rules! aggregate_column {
    ($name:ident, $bound:ident, $result:ty) => {
        /// A related field name or a typed column that supports this calculation.
        pub trait $name<N: Model>: Into<AttributeName> {
            #[doc(hidden)]
            fn decode(
                row: &Row,
                index: usize,
                field: Option<&str>,
            ) -> laravel::Result<serde_json::Value>;
        }

        impl<N: Model> $name<N> for &'static str {
            fn decode(
                row: &Row,
                index: usize,
                field: Option<&str>,
            ) -> laravel::Result<serde_json::Value> {
                Aggregate::decode_field::<N>(row, index, field)
            }
        }

        impl<N: Model, T: $bound + 'static> $name<N> for ModelColumn<N, T> {
            fn decode(
                row: &Row,
                index: usize,
                field: Option<&str>,
            ) -> laravel::Result<serde_json::Value> {
                Aggregate::decode::<$result>(row, index, field)
            }
        }
    };
}

#[cfg(feature = "database")]
aggregate_column!(IntoNumericColumn, Numeric, T::Sum);
#[cfg(feature = "database")]
aggregate_column!(IntoOrderedColumn, Ordered, T::Value);

#[cfg(feature = "database")]
macro_rules! aggregates {
    ($($method:ident $filtered:ident $bound:ident $needs_type:literal $decode:expr),+) => {
        impl<A> Column<A> {
            /// Removes the aggregate and restores the column's ordinary binding.
            #[must_use]
            pub fn without_aggregate(mut self) -> Self {
                self.cell.aggregate = None;
                self
            }

            /// Counts the related records.
            #[must_use]
            pub fn counts<M: Model>(self, relation: impl Relation<M>) -> Self {
                self.counts_where(relation, |_, query| query)
            }

            /// Counts related records matching the additional filters.
            #[must_use]
            pub fn counts_where<M: Model, N: Model>(mut self, relation: impl Relation<M, Related=N>, modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static) -> Self {
                self.cell.set_aggregate(Aggregate::new("count", relation, None, Expr::count, false, Aggregate::decode::<u64>, modify));
                self
            }

            /// Checks for related records.
            #[must_use]
            pub fn exists<M: Model>(self, relation: impl Relation<M>) -> Self {
                self.exists_where(relation, |_, query| query)
            }

            /// Checks for related records matching the additional filters.
            #[must_use]
            pub fn exists_where<M: Model, N: Model>(mut self, relation: impl Relation<M, Related=N>, modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static) -> Self {
                self.cell.set_aggregate(Aggregate::new("exists", relation, None, |field| field.count().gt(0).into_expr(), false, Aggregate::decode::<bool>, modify));
                self
            }

            $(
                #[doc = concat!("Computes `", stringify!($method), "` over a related column.")]
                #[must_use]
                pub fn $method<M: Model, N: Model, T: $bound<N>>(self, relation: impl Relation<M, Related=N>, column: T) -> Self {
                    self.$filtered(relation, column, |_, query| query)
                }

                #[doc = concat!("Computes `", stringify!($method), "` over related records matching the additional filters.")]
                #[must_use]
                pub fn $filtered<M: Model, N: Model, T: $bound<N>>(mut self, relation: impl Relation<M, Related=N>, column: T, modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static) -> Self {
                    self.cell.set_aggregate(Aggregate::new(stringify!($method), relation, Some(column.into()), Expr::$method, $needs_type, $decode, modify));
                    self
                }
            )+
        }
    };
}

#[cfg(feature = "database")]
aggregates!(
    sum sum_where IntoNumericColumn true T::decode,
    avg avg_where IntoNumericColumn false Aggregate::decode::<f64>,
    min min_where IntoOrderedColumn true T::decode,
    max max_where IntoOrderedColumn true T::decode
);

#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! column_database_builders {
    ($type:ident) => {
        $crate::column_database_builders!(@impl $type, sum sum_where IntoNumericColumn, avg avg_where IntoNumericColumn, min min_where IntoOrderedColumn, max max_where IntoOrderedColumn);
    };
    (@impl $type:ident, $($method:ident $filtered:ident $bound:ident),+) => {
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

            $crate::column_database_builders!(@filter counts_where);
            $crate::column_database_builders!(@filter exists_where);

            $(
                #[doc = concat!("Computes `", stringify!($method), "` over a related column.")]
                #[must_use]
                pub fn $method<M, N, T>(mut self, relation: impl $crate::__private::laravel::model::Relation<M, Related=N>, column: T) -> Self
                where M: $crate::__private::laravel::model::Model, N: $crate::__private::laravel::model::Model, T: $crate::tables::$bound<N> {
                    self.column = self.column.$method(relation, column);
                    self
                }

                #[doc = concat!("Computes `", stringify!($method), "` over related records matching the additional filters.")]
                #[must_use]
                pub fn $filtered<M, N, T>(mut self, relation: impl $crate::__private::laravel::model::Relation<M, Related=N>, column: T, modify: impl Fn(&$crate::Context, $crate::__private::laravel::db::Builder<N>) -> $crate::__private::laravel::db::Builder<N> + Send + Sync + 'static) -> Self
                where M: $crate::__private::laravel::model::Model, N: $crate::__private::laravel::model::Model, T: $crate::tables::$bound<N> {
                    self.column = self.column.$filtered(relation, column, modify);
                    self
                }
            )+
        }
    };
    (@filter $method:ident) => {
        /// Limits the calculation to related records matching the additional filters.
        #[must_use]
        pub fn $method<M, N>(mut self, relation: impl $crate::__private::laravel::model::Relation<M, Related=N>, modify: impl Fn(&$crate::Context, $crate::__private::laravel::db::Builder<N>) -> $crate::__private::laravel::db::Builder<N> + Send + Sync + 'static) -> Self
        where M: $crate::__private::laravel::model::Model, N: $crate::__private::laravel::model::Model {
            self.column = self.column.$method(relation, modify);
            self
        }
    };
}

#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! column_database_builders {
    ($type:ident) => {};
}
