package filament

import (
	"maps"
	"sync"
)

var (
	iconsMutex sync.RWMutex
	icons      = map[string]string{}
)

// RegisterIcons replaces Filament's default icons in every panel. Each key is an
// icon alias, such as [SupportIconAliasModalCloseButton], and each value
// another icon name, such as a Heroicon. Call it before the app starts serving
// requests. A later registration of the same alias replaces the earlier one.
func RegisterIcons(replacements map[string]string) {
	iconsMutex.Lock()
	defer iconsMutex.Unlock()

	maps.Copy(icons, replacements)
}

// ResolveIcon returns the icon name registered for alias, if any.
func ResolveIcon(alias string) (string, bool) {
	iconsMutex.RLock()
	defer iconsMutex.RUnlock()

	icon, ok := icons[alias]

	return icon, ok
}

func registeredIcons() map[string]string {
	iconsMutex.RLock()
	defer iconsMutex.RUnlock()

	if len(icons) == 0 {
		return nil
	}

	return maps.Clone(icons)
}

// Aliases of icons in shared components, such as modals and sections.
const (
	// SupportIconAliasBadgeDeleteButton is the icon of the button to remove a badge, such as a chosen option of a multiple select.
	SupportIconAliasBadgeDeleteButton = "badge.delete-button"
	// SupportIconAliasModalCloseButton is the icon of the button to close a modal.
	SupportIconAliasModalCloseButton = "modal.close-button"
	// SupportIconAliasSectionCollapseButton is the icon of the button to collapse a section.
	SupportIconAliasSectionCollapseButton = "section.collapse-button"
)

// Aliases of icons in actions and action groups.
const (
	// ActionsIconAliasActionGroupDropdownIndicator is the icon of the indicator on the trigger button of an action group's dropdown.
	ActionsIconAliasActionGroupDropdownIndicator = "actions::action-group.dropdown-indicator"
	// ActionsIconAliasActionGroupSubmenuIndicator is the icon of the indicator on the trigger of a nested action group.
	ActionsIconAliasActionGroupSubmenuIndicator = "actions::action-group.submenu-indicator"
)

// Aliases of icons in form fields.
const (
	// FormsIconAliasComponentsFileUploadActionsDownload is the icon of the button to download a file in a file upload field.
	FormsIconAliasComponentsFileUploadActionsDownload = "forms::components.file-upload.actions.download"
	// FormsIconAliasComponentsFileUploadActionsEdit is the icon of the button to edit an image in a file upload field.
	FormsIconAliasComponentsFileUploadActionsEdit = "forms::components.file-upload.actions.edit"
	// FormsIconAliasComponentsFileUploadActionsOpen is the icon of the button to open a file in a file upload field.
	FormsIconAliasComponentsFileUploadActionsOpen = "forms::components.file-upload.actions.open"
	// FormsIconAliasComponentsFileUploadActionsRemove is the icon of the button to remove a file from a file upload field.
	FormsIconAliasComponentsFileUploadActionsRemove = "forms::components.file-upload.actions.remove"
	// FormsIconAliasComponentsFileUploadActionsReorder is the icon of the button to reorder a file in a file upload field.
	FormsIconAliasComponentsFileUploadActionsReorder = "forms::components.file-upload.actions.reorder"
	// FormsIconAliasComponentsFileUploadEditorActionsDragCrop is the icon of the button to drag the crop box in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsDragCrop = "forms::components.file-upload.editor.actions.drag-crop"
	// FormsIconAliasComponentsFileUploadEditorActionsDragMove is the icon of the button to drag the image in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsDragMove = "forms::components.file-upload.editor.actions.drag-move"
	// FormsIconAliasComponentsFileUploadEditorActionsFlipHorizontal is the icon of the button to flip the image horizontally in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsFlipHorizontal = "forms::components.file-upload.editor.actions.flip-horizontal"
	// FormsIconAliasComponentsFileUploadEditorActionsFlipVertical is the icon of the button to flip the image vertically in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsFlipVertical = "forms::components.file-upload.editor.actions.flip-vertical"
	// FormsIconAliasComponentsFileUploadEditorActionsMoveDown is the icon of the button to move the image or crop box down in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsMoveDown = "forms::components.file-upload.editor.actions.move-down"
	// FormsIconAliasComponentsFileUploadEditorActionsMoveLeft is the icon of the button to move the image or crop box left in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsMoveLeft = "forms::components.file-upload.editor.actions.move-left"
	// FormsIconAliasComponentsFileUploadEditorActionsMoveRight is the icon of the button to move the image or crop box right in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsMoveRight = "forms::components.file-upload.editor.actions.move-right"
	// FormsIconAliasComponentsFileUploadEditorActionsMoveUp is the icon of the button to move the image or crop box up in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsMoveUp = "forms::components.file-upload.editor.actions.move-up"
	// FormsIconAliasComponentsFileUploadEditorActionsPrecision is the icon of the button to show the precise values in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsPrecision = "forms::components.file-upload.editor.actions.precision"
	// FormsIconAliasComponentsFileUploadEditorActionsReset is the icon of the button to reset the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsReset = "forms::components.file-upload.editor.actions.reset"
	// FormsIconAliasComponentsFileUploadEditorActionsRotateLeft is the icon of the button to rotate the image left in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsRotateLeft = "forms::components.file-upload.editor.actions.rotate-left"
	// FormsIconAliasComponentsFileUploadEditorActionsRotateRight is the icon of the button to rotate the image right in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsRotateRight = "forms::components.file-upload.editor.actions.rotate-right"
	// FormsIconAliasComponentsFileUploadEditorActionsZoomIn is the icon of the button to zoom in in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsZoomIn = "forms::components.file-upload.editor.actions.zoom-in"
	// FormsIconAliasComponentsFileUploadEditorActionsZoomOut is the icon of the button to zoom out in the image editor.
	FormsIconAliasComponentsFileUploadEditorActionsZoomOut = "forms::components.file-upload.editor.actions.zoom-out"
	// FormsIconAliasComponentsFileUploadFile is the icon of a file without a preview in a file upload field.
	FormsIconAliasComponentsFileUploadFile = "forms::components.file-upload.file"
	// FormsIconAliasComponentsFileUploadPlaceholder is the icon of the drop zone of an empty file upload field.
	FormsIconAliasComponentsFileUploadPlaceholder = "forms::components.file-upload.placeholder"
	// FormsIconAliasComponentsFileUploadPlaceholderAvatar is the icon of the drop zone of an empty avatar file upload field.
	FormsIconAliasComponentsFileUploadPlaceholderAvatar = "forms::components.file-upload.placeholder.avatar"
	// FormsIconAliasComponentsRepeaterActionsClone is the icon of the button to clone a repeater item.
	FormsIconAliasComponentsRepeaterActionsClone = "forms::components.repeater.actions.clone"
	// FormsIconAliasComponentsRepeaterActionsDelete is the icon of the button to delete a repeater item.
	FormsIconAliasComponentsRepeaterActionsDelete = "forms::components.repeater.actions.delete"
	// FormsIconAliasComponentsRepeaterActionsMoveDown is the icon of the button to move a repeater item down.
	FormsIconAliasComponentsRepeaterActionsMoveDown = "forms::components.repeater.actions.move-down"
	// FormsIconAliasComponentsRepeaterActionsMoveUp is the icon of the button to move a repeater item up.
	FormsIconAliasComponentsRepeaterActionsMoveUp = "forms::components.repeater.actions.move-up"
	// FormsIconAliasComponentsSelectActionsClear is the icon of the button to clear a select.
	FormsIconAliasComponentsSelectActionsClear = "forms::components.select.actions.clear"
	// FormsIconAliasComponentsTextInputActionsHidePassword is the icon of the button to hide the password in a text input.
	FormsIconAliasComponentsTextInputActionsHidePassword = "forms::components.text-input.actions.hide-password"
	// FormsIconAliasComponentsTextInputActionsShowPassword is the icon of the button to show the password in a text input.
	FormsIconAliasComponentsTextInputActionsShowPassword = "forms::components.text-input.actions.show-password"
)

// Aliases of icons in the panel layout.
const (
	// PanelsIconAliasTopbarGroupToggleButton is the icon of the button to open a navigation group in the topbar.
	PanelsIconAliasTopbarGroupToggleButton = "panels::topbar.group.toggle-button"
)
