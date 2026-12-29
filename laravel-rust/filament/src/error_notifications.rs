use std::collections::BTreeMap;

use serde::Serialize;

use crate::Context;
use crate::props::Prop;

/// What a panel or page shows when a request fails, by HTTP status code, with `""` for any
/// other status.
#[derive(Clone, Debug, Default)]
pub(crate) struct ErrorNotifications {
    pub(crate) enabled: Option<Prop<bool>>,
    entries: BTreeMap<String, Entry>,
}

#[derive(Clone, Debug)]
enum Entry {
    Shown {
        title: Prop<String>,
        body: Prop<String>,
    },
    Hidden,
    Disabled,
}

/// One entry of the `errorNotifications` page prop.
#[derive(Serialize)]
#[serde(untagged)]
pub(crate) enum ErrorNotification {
    Shown {
        title: String,
        #[serde(skip_serializing_if = "Option::is_none")]
        body: Option<String>,
    },
    Hidden {
        hidden: bool,
    },
    Disabled {
        disabled: bool,
    },
}

impl ErrorNotifications {
    #[cfg(feature = "database")]
    pub(crate) fn inherit(&mut self, defaults: &Self) {
        if self.enabled.is_none() {
            self.enabled.clone_from(&defaults.enabled);
        }
        for (key, entry) in &defaults.entries {
            self.entries
                .entry(key.clone())
                .or_insert_with(|| entry.clone());
        }
    }

    pub(crate) fn register(
        &mut self,
        status_code: Option<u16>,
        title: Prop<String>,
        body: Prop<String>,
    ) {
        self.entries
            .insert(key(status_code), Entry::Shown { title, body });
    }

    pub(crate) fn hide(&mut self, status_code: u16) {
        self.entries.insert(key(Some(status_code)), Entry::Hidden);
    }

    pub(crate) fn disable(&mut self, status_code: u16) {
        self.entries.insert(key(Some(status_code)), Entry::Disabled);
    }

    /// The page's entries over the panel's, with Filament's defaults for `419` and any other
    /// status, or `None` in debug mode or when the page or panel turns them off.
    pub(crate) async fn props(
        panel: &Self,
        page: Option<&Self>,
        context: &Context,
    ) -> laravel::Result<Option<BTreeMap<String, ErrorNotification>>> {
        if laravel::config().app.debug {
            return Ok(None);
        }
        let enabled = match page
            .and_then(|page| page.enabled.as_ref())
            .or(panel.enabled.as_ref())
        {
            Some(enabled) => enabled.resolve(context).await?,
            None => true,
        };
        if !enabled {
            return Ok(None);
        }
        let mut notifications = BTreeMap::new();
        for (status_code, entry) in page
            .into_iter()
            .flat_map(|page| &page.entries)
            .chain(&panel.entries)
        {
            if notifications.contains_key(status_code) {
                continue;
            }
            let notification = match entry {
                Entry::Shown { title, body } => ErrorNotification::Shown {
                    title: title.resolve(context).await?,
                    body: crate::page::filled(body.resolve(context).await?),
                },
                Entry::Hidden => ErrorNotification::Hidden { hidden: true },
                Entry::Disabled => ErrorNotification::Disabled { disabled: true },
            };
            notifications.insert(status_code.clone(), notification);
        }
        notifications
            .entry("419".to_owned())
            .or_insert_with(|| ErrorNotification::Shown {
                title: crate::localization::get(
                    "filament-panels::error-notifications.page_expired.title",
                ),
                body: Some(crate::localization::get(
                    "filament-panels::error-notifications.page_expired.body",
                )),
            });
        notifications
            .entry(String::new())
            .or_insert_with(|| ErrorNotification::Shown {
                title: crate::localization::get("filament-panels::error-notifications.title"),
                body: Some(crate::localization::get(
                    "filament-panels::error-notifications.body",
                )),
            });
        Ok(Some(notifications))
    }
}

fn key(status_code: Option<u16>) -> String {
    status_code.map_or_else(String::new, |status_code| status_code.to_string())
}
