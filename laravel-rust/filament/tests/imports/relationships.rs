use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::model::{BelongsTo, BelongsToMany};

use super::*;

#[model]
struct Category {
    id: i64,
    code: String,
    title: String,
    active: bool,
}

#[model]
struct Article {
    id: i64,
    name: String,
    price: f64,
    category_code: Option<String>,
    featured_id: Option<i64>,
    #[belongs_to(filter = Category::active.eq(true))]
    featured: BelongsTo<Option<Category>>,
    #[belongs_to(foreign_key = "category_code", owner_key = "code", filter = Category::active.eq(true))]
    category: BelongsTo<Option<Category>>,
    #[belongs_to_many(filter = Category::active.eq(true))]
    categories: BelongsToMany<Category>,
}

struct ArticleImporter {
    custom: bool,
    calls: Arc<AtomicUsize>,
}

impl Importer<Article> for ArticleImporter {
    type User = User;

    fn columns(&self) -> Vec<ImportColumn> {
        let mut category = ImportColumn::new("category").relationship(Article::category);
        let mut categories = ImportColumn::new("categories")
            .multiple("|")
            .relationship(Article::categories);
        if self.custom {
            let calls = self.calls.clone();
            category = category
                .ignore_blank_state(|context: Context| async move {
                    Ok(context.get("name") == "existing")
                })
                .relationship_resolve_using(move |_: Context, value: Value| {
                    calls.fetch_add(1, Ordering::SeqCst);
                    async move {
                        Category::query()
                            .filter(Category::code.eq(value.as_str().unwrap_or("1")))
                            .first()
                            .await
                    }
                });
            categories =
                categories.relationship_resolve_using(|_: Context, values: Value| async move {
                    Category::query()
                        .filter(Category::code.eq(values[0].as_str().unwrap()))
                        .get()
                        .await
                });
        } else {
            categories = categories.relationship_resolve_using([Category::code, Category::title]);
        }
        vec![
            ImportColumn::new(Article::name)
                .label("Headline")
                .validation_attribute(|_: Context| async {
                    Err(laravel::Error::msg("unexpected validation label"))
                })
                .numeric_decimal_places(|_: Context| async {
                    Err(laravel::Error::msg("unexpected precision"))
                }),
            ImportColumn::new(Article::price)
                .numeric(true)
                .numeric_decimal_places(2),
            category,
            categories,
            ImportColumn::new(Article::featured_id).relationship(Article::featured),
        ]
    }

    async fn resolve_record(
        &self,
        row: &ImportRow<Article>,
    ) -> laravel::Result<ImportRecord<Article>> {
        Ok(row
            .query()
            .filter(Article::name.eq(row.data["name"].as_str().unwrap()))
            .first()
            .await?
            .map_or(ImportRecord::Create, ImportRecord::Update))
    }

    fn before_fill(
        &self,
        row: &mut ImportRow<Article>,
    ) -> impl Future<Output = laravel::Result<()>> {
        if row.data["name"] == "changed" {
            row.data.insert("category".to_owned(), json!("01"));
        }
        ready(Ok(()))
    }

    fn before_save(
        &self,
        row: &mut ImportRow<Article>,
    ) -> impl Future<Output = laravel::Result<()>> {
        if row.data["name"] == "changed" {
            row.data.insert("categories".to_owned(), json!(["1"]));
        }
        ready(Ok(()))
    }
}

fn articles(custom: bool, calls: Arc<AtomicUsize>) -> Application {
    let import = ImportAction::new()
        .importer(ArticleImporter { custom, calls })
        .header_offset(2);
    let panel = Panel::new("staff")
        .can_access_panel::<User>(true)
        .database_notifications(true)
        .pages([Page::new("products").content([import])]);
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

async fn import(app: &Application, rows: &str) -> laravel::Result<String> {
    let (_, user) = seed().await?;
    let connection = db::default_connection()?;
    for statement in [
        "CREATE TABLE articles (id INTEGER PRIMARY KEY, name TEXT UNIQUE, price REAL, category_code TEXT, featured_id INTEGER)",
        "CREATE TABLE categories (id INTEGER PRIMARY KEY, code TEXT UNIQUE, title TEXT, active BOOLEAN)",
        "CREATE TABLE article_category (article_id INTEGER, category_id INTEGER, note TEXT, PRIMARY KEY(article_id, category_id))",
        "INSERT INTO articles VALUES (1,'existing',1,'other',NULL)",
        "INSERT INTO categories VALUES (1,'01','Same',1),(2,'1','Same',1),(3,'hidden','No',0),(4,'other','Different',1)",
        "INSERT INTO article_category VALUES (1,1,'keep'),(1,4,'previous')",
    ] {
        connection.query(statement).statement().await?;
    }
    let modal = app
        .post(PAGE)
        .acting_as(&user)
        .json(common::call(
            "import",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .text();
    assert!(
        modal.contains("-\\n-\\nname,price,category,categories"),
        "{modal}"
    );
    let csv = format!("info\ninfo\nname,price,category,categories,featured_id\n{rows}");
    let file = upload(app, &user, PAGE, &csv).await;
    let mapping = json!({"name":"name","price":"price","category":"category","categories":"categories","featured_id":"featured_id"});
    app.post(PAGE)
        .acting_as(&user)
        .json(submit(file, &mapping))
        .await
        .assert_ok()
        .assert_json_path("result.outcome", "accepted");
    work(app).await?;
    let notification = notification().await?;
    let body = app
        .get(link(&notification))
        .acting_as(&user)
        .await
        .assert_ok()
        .text();
    assert!(
        body.starts_with("\u{feff}-\n-\nname,price,category,categories,"),
        "{body}"
    );
    Ok(body)
}

#[laravel::test]
async fn rejects_invalid_utf8_after_the_signature_window_even_in_a_skipped_preamble()
-> laravel::Result<()> {
    let app = articles(false, Arc::default());
    app.scope(async || {
        let (_, user) = seed().await?;
        let mut contents = vec![b'x'; 9000];
        contents.extend_from_slice(b"\xff\ninfo\nname,price\nSample,1\n");
        let response = app.post(PAGE).acting_as(&user).header("x-filament-upload", "upload")
            .form([("component", "import")])
            .attach("file", Attachment::from_data(contents, "products.csv").mime("text/csv"))
            .await;
        let file = json!({"reference": response.assert_status(201).json()["reference"], "name": "products.csv"});
        app.post(PAGE).acting_as(&user).json(submit(file, &json!({"name":"name","price":"price"})))
            .await
            .assert_ok()
            .assert_json_path("result.errors.file", "Upload a UTF-8 CSV file with unique column headings and at least one data row.");
        assert_eq!(db::table("jobs").count().await?, 0);
        Ok(())
    }).await
}

#[laravel::test]
async fn matches_the_owner_key_and_all_scoped_pivot_matches_without_replacing_existing_links()
-> laravel::Result<()> {
    let app = articles(false, Arc::default());
    app.scope(async || {
        let body = import(
            &app,
            concat!(
                "existing,1.234,01,Same|Same,1\n",
                "existing,1.005,01,other|Different,2\n",
                "missing,1,1,Same|missing,1\n",
                "filtered,1,hidden,Same,1\n",
                "forbidden,1,1,Same|hidden,1\n",
                "inactive,1,1,Same,3\n",
            ),
        )
        .await?;
        for name in ["missing", "filtered", "forbidden", "inactive"] {
            assert!(body.contains(name), "{body}");
        }
        assert!(!body.contains("existing"), "{body}");
        let record = Article::find_or_fail(1).await?;
        assert_eq!(record.category_code.as_deref(), Some("01"));
        assert_eq!(record.featured_id, Some(2));
        assert_eq!(record.price, 1.01);
        assert_eq!(db::table("articles").count().await?, 1);
        assert_eq!(db::table("article_category").count().await?, 3);
        for note in ["keep", "previous"] {
            assert_eq!(
                db::table("article_category")
                    .filter(db::col("note").eq(note))
                    .count()
                    .await?,
                1
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn verifies_custom_resolvers_once_per_value_and_reloads_hook_changes() -> laravel::Result<()>
{
    let calls = Arc::new(AtomicUsize::new(0));
    let app = articles(true, calls.clone());
    app.scope(async || {
        let body = import(
            &app,
            concat!(
                "changed,-1.005,other,other,1\n",
                "short,1,01,01|1,1\n",
                "filtered,1,hidden,01,1\n",
                "forbidden,1,01,hidden,1\n",
                "blank,1,,01,1\n",
                "existing,1,,01,1\n",
            ),
        )
        .await?;
        assert_eq!(calls.load(Ordering::SeqCst), 6);
        assert_eq!(
            Article::find_or_fail(1).await?.category_code.as_deref(),
            Some("other")
        );
        assert_eq!(
            Article::find_or_fail(3).await?.category_code.as_deref(),
            Some("1")
        );
        for name in ["short", "filtered", "forbidden"] {
            assert!(body.contains(name), "{body}");
        }
        assert!(!body.contains("changed"), "{body}");
        let record = Article::find_or_fail(2).await?;
        assert_eq!(record.category_code.as_deref(), Some("01"));
        assert_eq!(record.price, -1.01);
        assert_eq!(
            db::table("article_category")
                .filter(db::col("article_id").eq(2))
                .value::<i64>("category_id")
                .await?,
            Some(2)
        );
        Ok(())
    })
    .await
}
