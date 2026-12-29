use app::models::{Post, PostNote, User};
use filament::forms::RichContentRenderer;
use laravel::model::{create, update};
use laravel::testing::prelude::*;

#[laravel::test]
async fn creating_a_post_replaces_its_subject_and_reauthorizes_it_on_the_next_request(
    app: Application,
) {
    let user = User::factory().create().await.expect("user");
    app.get("/app/posts")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.2.props.content",
            "No post has been created yet.",
        );
    assert_eq!(Post::query().count().await.expect("count"), 0);

    let created = app.post("/app/posts").acting_as(&user)
        .json(json!({ "component": "post", "method": "submit", "state": { "headline": "First post", "body": null, "user_id": -1, "notes": ["new"], "notes.new.body": "Review draft" } }))
        .await;
    created
        .assert_ok()
        .assert_json_missing_path("errors")
        .assert_json_missing_path("submitted.editBaseline")
        .assert_json_path("submitted.state.headline", "First post");
    let mut post = Post::query().first().await.expect("query").expect("post");
    assert_eq!(post.title, "First post");
    assert_eq!(post.user_id, user.id);
    assert!(post.body.is_none());
    let note = PostNote::query()
        .first()
        .await
        .expect("query")
        .expect("note");
    assert_eq!(note.post_id, post.id);
    assert_eq!(note.body, "Review draft");
    created.assert_json_fragment(json!({"notes.0._record": note.id}));
    created.assert_json_path(
        "submitted.schema.2.props.content",
        format!("Editing post {}", post.id),
    );
    app.get("/app/posts")
        .acting_as(&user)
        .with_cookies_from(&created)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.2.props.content",
            format!("Editing post {}", post.id),
        )
        .equals("page.schema.0.schema.0.props.state.headline", "First post");

    let body = "<h2>News</h2><p>A <strong>note</strong></p>";
    let document = RichContentRenderer::new(body).to_array().to_string();
    let updated = app
        .post("/app/posts")
        .acting_as(&user)
        .with_cookies_from(&created)
        .json(json!({ "component": "post", "method": "submit", "state": {
            "headline": "Updated post", "body": { "document": document }, "notes": ["new", "retained"],
            "notes.retained._record": note.id, "notes.retained.body": "Reviewed", "notes.new.body": "Publish tomorrow"
        } }))
        .await;
    updated
        .assert_ok()
        .assert_json_path("submitted.state.headline", "Updated post")
        .assert_json_path(
            "submitted.schema.4.props.items.0.text",
            json!({"html": body, "plain": "News A note"}),
        )
        .assert_json_fragment(
            json!({"notes.0.body": "Publish tomorrow", "notes.1._record": note.id}),
        );
    assert_eq!(Post::query().count().await.expect("count"), 1);
    post = Post::find_or_fail(post.id).await.expect("post");
    assert_eq!(post.title, "Updated post");
    assert_eq!(post.body.as_deref(), Some(body));
    assert_eq!(PostNote::query().count().await.expect("count"), 2);
    assert_eq!(
        PostNote::find_or_fail(note.id).await.expect("note").body,
        "Reviewed"
    );
    app.post("/app/posts").acting_as(&user).with_cookies_from(&updated)
        .json(json!({"component": "post", "method": "submit", "state": {"headline": "Updated post", "body": { "document": document }, "notes": []}}))
        .await.assert_ok().assert_json_missing_path("errors");
    assert_eq!(PostNote::query().count().await.expect("count"), 0);

    let other_user = User::factory().create().await.expect("user");
    update!(post {
        user_id: other_user.id
    })
    .await
    .expect("transfer");
    app.get("/app/posts")
        .acting_as(&user)
        .with_cookies_from(&updated)
        .await
        .assert_status(404);
}

#[laravel::test]
async fn only_the_server_selected_owned_post_can_be_edited(app: Application) {
    let user = User::factory().create().await.expect("user");
    let owned = Post::factory()
        .for_(Post::user, &user)
        .create()
        .await
        .expect("owned");
    let foreign = create!(Post::factory() { title: "Other user's post" })
        .await
        .expect("foreign");
    let selection = json!({ "post_editor": { user.id.to_string(): owned.id } });
    let opened = app
        .get("/app/posts")
        .acting_as(&user)
        .with_session(selection.clone())
        .await;
    opened.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.0.props.state.headline",
        owned.title.clone(),
    );
    app.post("/app/posts").acting_as(&user).with_session(selection)
        .json(json!({ "component": "post", "method": "submit", "state": { "headline": "Owned update", "body": null, "id": foreign.id } }))
        .await.assert_ok().assert_json_missing_path("errors");
    assert_eq!(
        Post::find_or_fail(owned.id).await.expect("owned").title,
        "Owned update"
    );
    assert_eq!(
        Post::find_or_fail(foreign.id).await.expect("foreign").title,
        foreign.title
    );

    for selected in [foreign.id, foreign.id + 1000] {
        let selection = json!({ "post_editor": { user.id.to_string(): selected } });
        app.get("/app/posts")
            .acting_as(&user)
            .with_session(selection.clone())
            .await
            .assert_status(404);
        app.post("/app/posts")
            .acting_as(&user)
            .with_session(selection)
            .json(
                json!({ "component": "post", "method": "submit", "state": { "headline": "Denied" } }),
            )
            .await
            .assert_status(404);
    }
    assert_eq!(Post::query().count().await.expect("count"), 2);
}
