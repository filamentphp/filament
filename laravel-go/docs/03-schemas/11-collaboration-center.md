---
title: Collaboration center
---

## Adding a collaboration center to a page

Add `schemas.NewCollaborationCenter()` to a [page](../panels/pages) or dashboard to bring [discussions](10-discussions.md) together across the current panel and tenant. You don't need to enable [database notifications](../10-notifications/02-database-notifications.md) or add an [inbox](09-inbox.md).

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("collaboration-center").
	Content([]filament.Component{
		schemas.NewCollaborationCenter(),
	})
```

## Resuming agent conversations

When you enable an [agent](../02-panels/10-agents.md), **Conversations** lists private conversations and shared answers you can still access. Opening a conversation keeps its original page and record, even if you've navigated elsewhere.

## Finding discussions

**Joined** lists discussions you've posted in or replied to. **Following** lists discussions you follow, even if you haven't posted. Both open the latest message when there is one.

**Unread** lists unread messages, including those in discussions you haven't joined or followed. **Mentions** lists messages that mention you, even after you've read them. Select a message to open it in the discussion.

Use **Mark as read** in the discussion to mark a message as read. Opening or reading a discussion leaves notifications, review requests and inbox items unchanged.

## Linking back to discussions

Run the [discussion migrations](10-discussions.md#adding-a-discussion-to-a-page). Older messages appear once someone posts in or follows the discussion after the upgrade.

Keep the page route, timeline key and discussion name stable. The center can only link to timelines that open directly from the page URL, so it excludes messages posted in modals and repeater items.

Each time the center loads discussions, Filament runs the component's or resource's [participant check](10-discussions.md#sharing-a-participant-check) for each location. Only accessible discussions contribute to previews, counts and links.
