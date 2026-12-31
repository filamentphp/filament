use filament::history::{Change, Tracking};
use filament::resources::{Attribute, Resource};
use filament::schemas::Timeline;
use filament::{Actor, History, Page, Panel, Subject};
use laravel::Application;
use laravel::db;
use laravel::foundation::ApplicationBuilder;
use laravel::http::{Next, Request, Response, middleware};

use super::persistence::{self, Article};

db::migrations!(fn migrations = "tests/fixtures/history");

#[derive(Clone)]
struct Viewer {
    title: bool,
    history: bool,
}

#[middleware]
async fn viewer(mut request: Request, next: Next) -> laravel::Result<Response> {
    let viewer = Viewer {
        title: request.header("X-Hide-Title").is_none(),
        history: request.header("X-Hide-History").is_none(),
    };
    request.extensions_mut().insert(viewer);
    Ok(next.run(request).await)
}

pub(super) fn panel() -> Panel {
    let posts = Resource::new(Article::query).slug("posts").attributes([
        Attribute::new(Article::title).readable(|access: &Viewer| access.title),
        Attribute::new(Article::owner),
    ]);
    let history = History::record_from_extension::<Article, Viewer>("posts")
        .realtime(true)
        .authorize_using(|access: &Viewer, _: &Article| access.history);
    let article =
        Subject::of::<Article>().resolve_using(|_| async { Article::find_or_fail(7).await });
    Panel::new("admin")
        .middleware(viewer)
        .resources([posts])
        .pages(
            [Page::new("history").content([Timeline::new().subject(article).sources([history])])],
        )
}

pub(super) async fn app(builder: ApplicationBuilder) -> laravel::Result<Application> {
    let app = builder
        .with_migrations(persistence::migrations())
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                History::new().observe::<Article>(
                    Tracking::new()
                        .fields([Article::title])
                        .without_values(["owner"]),
                ),
            );
        })
        .create();
    app.scope(async || {
        persistence::seed().await?;
        let mut article = Article::find_or_fail(7).await?;
        Change::new("import")
            .performed_by(Actor::process("catalog"))
            .reason("New brief")
            .group("batch-7")
            .run(async || article.update().title("Revised").owner("private").await)
            .await?;
        let rollback = db::transaction(async |_| {
            article.update().title("Rolled back").await?;
            Err::<(), _>(laravel::abort(409))
        })
        .await;
        assert_eq!(rollback.unwrap_err().status(), 409);
        Ok::<_, laravel::Error>(())
    })
    .await?;
    Ok(app)
}
