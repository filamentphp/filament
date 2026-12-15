use std::collections::BTreeMap;
use std::sync::{LazyLock, PoisonError, RwLock};

static ICONS: LazyLock<RwLock<BTreeMap<String, String>>> = LazyLock::new(RwLock::default);

/// Replaces Filament's default icons in every panel.
#[derive(Clone, Copy, Debug)]
pub struct FilamentIcon;

impl FilamentIcon {
    /// Replaces the icon of each alias, such as [`SupportIconAlias::MODAL_CLOSE_BUTTON`], with
    /// another icon name, such as a [`Heroicon`](crate::Heroicon). Call it before the app starts
    /// serving requests. A later registration of the same alias replaces the earlier one.
    pub fn register<Alias, Icon>(icons: impl IntoIterator<Item = (Alias, Icon)>)
    where
        Alias: Into<String>,
        Icon: Into<String>,
    {
        let mut registered = ICONS.write().unwrap_or_else(PoisonError::into_inner);

        for (alias, icon) in icons {
            registered.insert(alias.into(), icon.into());
        }
    }

    /// The icon name registered for `alias`, if any.
    #[must_use]
    pub fn resolve(alias: &str) -> Option<String> {
        ICONS
            .read()
            .unwrap_or_else(PoisonError::into_inner)
            .get(alias)
            .cloned()
    }

    pub(crate) fn icons() -> BTreeMap<String, String> {
        ICONS.read().unwrap_or_else(PoisonError::into_inner).clone()
    }
}

/// Aliases of icons in shared components, such as modals and sections.
#[derive(Clone, Copy, Debug)]
pub struct SupportIconAlias;

impl SupportIconAlias {
    /// Button to remove a badge, such as a chosen option of a multiple select.
    pub const BADGE_DELETE_BUTTON: &str = "badge.delete-button";
    /// Button to close a modal.
    pub const MODAL_CLOSE_BUTTON: &str = "modal.close-button";
    /// Button to collapse a section.
    pub const SECTION_COLLAPSE_BUTTON: &str = "section.collapse-button";
}

/// Aliases of icons in actions and action groups.
#[derive(Clone, Copy, Debug)]
pub struct ActionsIconAlias;

impl ActionsIconAlias {
    /// Indicator on the trigger button of an action group's dropdown.
    pub const ACTION_GROUP_DROPDOWN_INDICATOR: &str = "actions::action-group.dropdown-indicator";
    /// Indicator on the trigger of a nested action group.
    pub const ACTION_GROUP_SUBMENU_INDICATOR: &str = "actions::action-group.submenu-indicator";
}

/// Aliases of icons in form fields.
#[derive(Clone, Copy, Debug)]
pub struct FormsIconAlias;

impl FormsIconAlias {
    /// Button to download a file in a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_ACTIONS_DOWNLOAD: &str =
        "forms::components.file-upload.actions.download";
    /// Button to edit an image in a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_ACTIONS_EDIT: &str =
        "forms::components.file-upload.actions.edit";
    /// Button to open a file in a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_ACTIONS_OPEN: &str =
        "forms::components.file-upload.actions.open";
    /// Button to remove a file from a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_ACTIONS_REMOVE: &str =
        "forms::components.file-upload.actions.remove";
    /// Button to reorder a file in a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_ACTIONS_REORDER: &str =
        "forms::components.file-upload.actions.reorder";
    /// Button to drag the crop box in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_DRAG_CROP: &str =
        "forms::components.file-upload.editor.actions.drag-crop";
    /// Button to drag the image in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_DRAG_MOVE: &str =
        "forms::components.file-upload.editor.actions.drag-move";
    /// Button to flip the image horizontally in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_FLIP_HORIZONTAL: &str =
        "forms::components.file-upload.editor.actions.flip-horizontal";
    /// Button to flip the image vertically in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_FLIP_VERTICAL: &str =
        "forms::components.file-upload.editor.actions.flip-vertical";
    /// Button to move the image or crop box down in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_MOVE_DOWN: &str =
        "forms::components.file-upload.editor.actions.move-down";
    /// Button to move the image or crop box left in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_MOVE_LEFT: &str =
        "forms::components.file-upload.editor.actions.move-left";
    /// Button to move the image or crop box right in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_MOVE_RIGHT: &str =
        "forms::components.file-upload.editor.actions.move-right";
    /// Button to move the image or crop box up in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_MOVE_UP: &str =
        "forms::components.file-upload.editor.actions.move-up";
    /// Button to show the precise values in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_PRECISION: &str =
        "forms::components.file-upload.editor.actions.precision";
    /// Button to reset the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_RESET: &str =
        "forms::components.file-upload.editor.actions.reset";
    /// Button to rotate the image left in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_ROTATE_LEFT: &str =
        "forms::components.file-upload.editor.actions.rotate-left";
    /// Button to rotate the image right in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_ROTATE_RIGHT: &str =
        "forms::components.file-upload.editor.actions.rotate-right";
    /// Button to zoom in in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_ZOOM_IN: &str =
        "forms::components.file-upload.editor.actions.zoom-in";
    /// Button to zoom out in the image editor.
    pub const COMPONENTS_FILE_UPLOAD_EDITOR_ACTIONS_ZOOM_OUT: &str =
        "forms::components.file-upload.editor.actions.zoom-out";
    /// A file without a preview in a file upload field.
    pub const COMPONENTS_FILE_UPLOAD_FILE: &str = "forms::components.file-upload.file";
    /// Drop zone of an empty file upload field.
    pub const COMPONENTS_FILE_UPLOAD_PLACEHOLDER: &str =
        "forms::components.file-upload.placeholder";
    /// Drop zone of an empty avatar file upload field.
    pub const COMPONENTS_FILE_UPLOAD_PLACEHOLDER_AVATAR: &str =
        "forms::components.file-upload.placeholder.avatar";
    /// Button to clone a repeater item.
    pub const COMPONENTS_REPEATER_ACTIONS_CLONE: &str = "forms::components.repeater.actions.clone";
    /// Button to delete a repeater item.
    pub const COMPONENTS_REPEATER_ACTIONS_DELETE: &str =
        "forms::components.repeater.actions.delete";
    /// Button to move a repeater item down.
    pub const COMPONENTS_REPEATER_ACTIONS_MOVE_DOWN: &str =
        "forms::components.repeater.actions.move-down";
    /// Button to move a repeater item up.
    pub const COMPONENTS_REPEATER_ACTIONS_MOVE_UP: &str =
        "forms::components.repeater.actions.move-up";
    /// Button to clear a select.
    pub const COMPONENTS_SELECT_ACTIONS_CLEAR: &str = "forms::components.select.actions.clear";
    /// Button to hide the password in a text input.
    pub const COMPONENTS_TEXT_INPUT_ACTIONS_HIDE_PASSWORD: &str =
        "forms::components.text-input.actions.hide-password";
    /// Button to show the password in a text input.
    pub const COMPONENTS_TEXT_INPUT_ACTIONS_SHOW_PASSWORD: &str =
        "forms::components.text-input.actions.show-password";
}

/// Aliases of icons in the panel layout.
#[derive(Clone, Copy, Debug)]
pub struct PanelsIconAlias;

impl PanelsIconAlias {
    /// Button to open a navigation group in the topbar.
    pub const TOPBAR_GROUP_TOGGLE_BUTTON: &str = "panels::topbar.group.toggle-button";
}
