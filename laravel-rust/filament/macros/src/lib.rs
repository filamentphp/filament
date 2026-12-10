//! Procedural macros for Filament for Laravel Rust. Use them through `filament-laravel`, which
//! re-exports each one beside the trait it implements.

use proc_macro::TokenStream;
use quote::quote;
use syn::{Data, DeriveInput, Error, Fields, parse_macro_input};

/// Implements `filament::Variants` for a fieldless enum, listing its variants in declaration
/// order. `filament::Variants` documents it.
#[proc_macro_derive(Variants)]
pub fn variants(input: TokenStream) -> TokenStream {
    let input = parse_macro_input!(input as DeriveInput);

    let Data::Enum(data) = &input.data else {
        return Error::new_spanned(&input.ident, "`#[derive(Variants)]` goes on an enum")
            .to_compile_error()
            .into();
    };

    let mut variants = Vec::new();

    for variant in &data.variants {
        if !matches!(variant.fields, Fields::Unit) {
            return Error::new_spanned(
                variant,
                "`#[derive(Variants)]` lists fieldless variants only, as in `enum Status { Draft, Published }`",
            )
            .to_compile_error()
            .into();
        }

        variants.push(&variant.ident);
    }

    let name = &input.ident;
    let visibility = &input.vis;
    let (impl_generics, type_generics, where_clause) = input.generics.split_for_impl();

    // An enum's name is only a type, so a constant can share it, as a unit struct's name is
    // both. Constants can't be generic, so a generic enum has none.
    let constant = input.generics.params.is_empty().then(|| {
        quote! {
            #[doc(hidden)]
            #[allow(non_upper_case_globals, reason = "named like the enum, so `.options(Status)` reads as the enum")]
            #visibility const #name: ::filament::VariantsOf<#name> = ::filament::VariantsOf::new();
        }
    });

    quote! {
        impl #impl_generics ::filament::Variants for #name #type_generics #where_clause {
            const VARIANTS: &'static [Self] = &[#(Self::#variants),*];
        }

        #constant
    }
    .into()
}
