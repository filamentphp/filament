//! Laravel generates inherent methods for every model, so Clippy cannot name them
//! all in `disallowed-methods`. Inspect paths, including references inside macros.

use std::collections::BTreeMap;
use std::fs;
use std::path::Path;

use proc_macro2::{Delimiter, TokenStream, TokenTree};

#[test]
fn framework_queries_start_with_the_current_context() {
    let mut violations = Vec::new();
    check_directory(Path::new("src"), &mut violations);
    assert!(
        violations.is_empty(),
        "Use context.new_query::<M>()? or ModelPersistence for tenant ownership:\n{}",
        violations.join("\n")
    );
}

fn check_directory(directory: &Path, violations: &mut Vec<String>) {
    for entry in fs::read_dir(directory).unwrap() {
        let path = entry.unwrap().path();
        if path.is_dir() {
            check_directory(&path, violations);
        } else if path.extension().is_some_and(|extension| extension == "rs") {
            let source = fs::read_to_string(&path).unwrap();
            check_source(&source, &mut |name, line| {
                violations.push(format!("{}:{line}: {name}", path.display()));
            });
        }
    }
}

fn check_source(source: &str, report: &mut impl FnMut(&str, usize)) {
    // A non-model type may have a method with the same name. Justify one use on the next line.
    let mut exceptions = BTreeMap::new();
    for (index, line) in source.lines().enumerate() {
        if let Some(value) = line.trim_start().strip_prefix("// tenantquery:allow ") {
            exceptions.insert(index + 2, value);
        }
    }
    check_paths(source.parse().unwrap(), &mut |name, line| {
        if let Some((method, reason)) = exceptions.get(&line).and_then(|s| s.split_once(':'))
            && method == name
            && !reason.trim().is_empty()
        {
            exceptions.remove(&line);
        } else {
            report(name, line);
        }
    });
    for line in exceptions.keys() {
        report("unused tenantquery exception", line - 1);
    }
}

fn check_paths(tokens: TokenStream, report: &mut impl FnMut(&str, usize)) {
    let mut colons = 0;
    let mut attribute = false;
    let mut dot = false;
    let mut tokens = tokens.into_iter().peekable();
    while let Some(token) = tokens.next() {
        match &token {
            TokenTree::Punct(punctuation) if punctuation.as_char() == ':' => {
                colons += 1;
                continue;
            }
            TokenTree::Ident(ident) if colons == 2 || dot => {
                let name = ident.to_string();
                let name = name.trim_start_matches("r#");
                let is_macro =
                    matches!(tokens.peek(), Some(TokenTree::Punct(mark)) if mark.as_char() == '!');
                let generated = matches!(
                    name,
                    "fresh"
                        | "refresh"
                        | "load_where"
                        | "load_missing"
                        | "load_count"
                        | "load_exists"
                        | "delete_quietly"
                        | "update_values"
                );
                let associated = colons == 2
                    && matches!(
                        name,
                        "query"
                            | "all"
                            | "find"
                            | "find_or_fail"
                            | "find_many"
                            | "first_where"
                            | "load"
                            | "first_or_create"
                            | "update_or_create"
                            | "create"
                            | "insert"
                            | "upsert"
                            | "destroy"
                    );
                let loads_relation = dot && name == "load" && is_relation_load(tokens.peek());
                if !is_macro && (generated || associated || loads_relation) {
                    report(name, ident.span().start().line);
                }
            }
            TokenTree::Group(group) => {
                // `#[laravel::query]` parses URL parameters.
                if !attribute || group.delimiter() != Delimiter::Bracket {
                    check_paths(group.stream(), report);
                }
            }
            _ => {}
        }
        colons = 0;
        dot = matches!(&token, TokenTree::Punct(punctuation) if punctuation.as_char() == '.');
        attribute = matches!(token, TokenTree::Punct(punctuation) if punctuation.as_char() == '#');
    }
}

// The generated `record.load(relations)` takes one argument. Skip atomic loads,
// configuration loaders with no arguments and persistence's two-argument load.
fn is_relation_load(next: Option<&TokenTree>) -> bool {
    let Some(TokenTree::Group(arguments)) = next else {
        return false;
    };
    let mut arguments = arguments.stream().into_iter().peekable();
    if arguments.peek().is_none()
        || matches!(arguments.peek(), Some(TokenTree::Ident(name)) if name == "Ordering")
    {
        return false;
    }
    while let Some(token) = arguments.next() {
        if matches!(token, TokenTree::Punct(mark) if mark.as_char() == ',') {
            return arguments.peek().is_none();
        }
    }
    true
}

#[test]
fn generated_queries_are_distinct_from_scoped_builder_calls_and_request_parameters() {
    let mut found = Vec::new();
    check_source(
        r#"
            #[laravel::query] struct Search;
            let factory = Project::query;
            let records = [Project::r#all(), Project::find_many(ids)];
            render!(Project::find(1));
            project.load_missing(Project::tasks);
            context.new_query::<Project>()?.find(1);
            laravel::db::query!("select 1");
            // tenantquery:allow create: This creates a file.
            std::fs::File::create(path);
            // tenantquery:allow find: Resource lookup already checks ownership.
            (Resource::find, Project::find);
            // tenantquery:allow query:
            Project::query();
            project.load(Project::tasks,);
            counter.load(Ordering::Relaxed);
            config.load();
            mapping.load(context, record);
            let example = "Project::query()";
            // Project::all()
        "#,
        &mut |name, line| found.push((name.to_owned(), line)),
    );
    assert_eq!(
        found,
        [
            ("query".to_owned(), 3),
            ("all".to_owned(), 4),
            ("find_many".to_owned(), 4),
            ("find".to_owned(), 5),
            ("load_missing".to_owned(), 6),
            ("find".to_owned(), 12),
            ("query".to_owned(), 14),
            ("load".to_owned(), 15),
            ("unused tenantquery exception".to_owned(), 13),
        ]
    );
}
