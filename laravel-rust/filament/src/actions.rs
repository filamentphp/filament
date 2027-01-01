//! Actions: buttons that run an operation, and groups of them.

mod action;
mod action_group;
#[cfg(feature = "database")]
mod api;
#[cfg(feature = "database")]
mod approval;
#[cfg(feature = "database")]
mod approvals;
#[cfg(feature = "database")]
mod bulk;
#[cfg(feature = "database")]
mod bulk_action;
#[cfg(feature = "database")]
mod create_action;
#[cfg(feature = "database")]
mod delete_action;
#[cfg(feature = "database")]
mod delete_bulk_action;
#[cfg(feature = "database")]
mod edit_action;
#[cfg(feature = "database")]
mod export_action;
#[cfg(feature = "database")]
pub mod exports;
#[cfg(feature = "database")]
pub(crate) mod files;
mod handle;
#[cfg(feature = "database")]
mod import_action;
#[cfg(feature = "database")]
pub mod imports;
#[cfg(feature = "database")]
mod parent_relationship;
#[cfg(feature = "database")]
pub(crate) mod pivot_attributes;
#[cfg(feature = "database")]
mod receipts;
#[cfg(feature = "database")]
mod records;
#[cfg(feature = "database")]
mod relationship_action;
#[cfg(feature = "database")]
mod replicate_action;
#[cfg(feature = "database")]
mod resource_action;
#[cfg(feature = "database")]
mod reviewer;
#[cfg(feature = "database")]
mod save_record;
#[cfg(feature = "database")]
mod source;
#[cfg(feature = "agents")]
mod task;
#[cfg(feature = "database")]
pub(crate) use crate::persistence::model::WriteHooks;
#[cfg(feature = "database")]
pub(crate) use source::SourceWrite;
#[cfg(feature = "database")]
mod view_action;

#[cfg(feature = "database")]
pub use crate::persistence::model::{SaveData as CreateData, SaveData as EditData};
pub use action::{Action, ActionFormModal, FormFill, ParentActions, ParentForm};
#[cfg(feature = "database")]
pub(crate) use action::{ActionExposure, ActionHost, HandlerKind, ResourceAbility};
pub use action_group::{ActionGroup, ActionGroupItem};
#[cfg(feature = "database")]
pub use api::{ActionApi, StaleRecord};
#[cfg(feature = "database")]
pub(crate) use api::{ActionResponse, Description, Exposed};
#[cfg(feature = "agents")]
pub(crate) use api::{Document, tool_document};
#[cfg(feature = "database")]
pub use approval::{
    Approval, ApprovalContext, ApprovalDecision, ApprovalRequest, ApprovalRounds, ApprovalStatus,
    DecideApproval, RequestApproval,
};
#[cfg(feature = "database")]
pub use approvals::Approvals;
#[cfg(feature = "database")]
pub(crate) use approvals::{RecoveryApprovals, RecoveryFields, RecoveryRound};
#[cfg(feature = "database")]
pub use bulk::{ActionFailed, BulkResult, BulkStatus, RunBulk};
#[cfg(feature = "database")]
pub use bulk_action::BulkAction;
#[cfg(feature = "database")]
pub use create_action::CreateAction;
#[cfg(feature = "database")]
pub use delete_action::DeleteAction;
#[cfg(feature = "database")]
pub use delete_bulk_action::{DeleteBulkAction, FailureTitle};
#[cfg(feature = "database")]
pub use edit_action::EditAction;
#[cfg(feature = "database")]
pub use export_action::{ExportAction, ExportBulkAction};
pub(crate) use handle::Actions;
pub use handle::{ActionHandle, Handler, RegisteredAction};
#[cfg(feature = "database")]
pub(crate) use handle::{Placement, UiHandler};
#[cfg(feature = "database")]
pub use import_action::ImportAction;
#[cfg(feature = "database")]
pub(crate) use parent_relationship::{Membership, ParentRelationship};
#[cfg(feature = "database")]
pub(crate) use pivot_attributes::PivotAttributes;
#[cfg(feature = "database")]
pub(crate) use receipts::Pending;
#[cfg(feature = "database")]
pub(crate) use receipts::REQUEST_ID_PATTERN;
#[cfg(feature = "database")]
pub use receipts::{ActionReceipt, ActionReceiptIdentity, ActionReceipts, ResultContext};
#[cfg(feature = "database")]
pub(crate) use records::ActionRecords;
#[cfg(feature = "database")]
pub use relationship_action::{
    AssociateAction, AttachAction, DetachAction, DissociateAction, RecordSelectSearchColumns,
    RecordTitle,
};
#[cfg(feature = "database")]
pub use replicate_action::ReplicateAction;
#[cfg(feature = "database")]
pub use resource_action::ActionRecord;
#[cfg(feature = "database")]
pub(crate) use save_record::ActionForm;
#[cfg(feature = "database")]
pub use save_record::PreservedData;
#[cfg(feature = "agents")]
pub(crate) use task::Confirmation;
#[cfg(feature = "database")]
pub use view_action::ViewAction;

/// Adds the methods that choose how an action or an action group is drawn.
macro_rules! trigger_methods {
    ($owner:ident) => {
        impl $owner {
            /// Pass a trigger, such as `Link::new().size(Size::Small)`, to replace the trigger
            /// and drop earlier callbacks, or a closure such as
            /// `|trigger: Trigger| trigger.tooltip("Edit")` or `|link: Link| link.size(Size::Small)`
            /// to customize the trigger it ends up with when it renders, after shortcuts such as
            /// [`link()`](Self::link) and the default from the slot it's in. Callbacks run in the
            /// order they were added. A closure for one kind fails the render when the trigger
            /// is another.
            #[must_use]
            pub fn trigger<Kind>(
                mut self,
                trigger: impl crate::schemas::TriggerConfiguration<Kind>,
            ) -> Self {
                self.triggers.configure(trigger.into_change());
                self
            }

            /// Sets the trigger to use unless [`trigger()`](Self::trigger) or a shortcut such
            /// as [`link()`](Self::link) sets one, regardless of order. That trigger uses this
            /// one's size unless it sets its own.
            #[must_use]
            pub fn default_trigger(mut self, trigger: impl Into<crate::schemas::Trigger>) -> Self {
                self.triggers.set_default(trigger.into());
                self
            }

            /// Draws it as a button, keeping the trigger callbacks.
            #[must_use]
            pub fn button(mut self) -> Self {
                self.triggers.set(crate::schemas::Button::new());
                self
            }

            /// Draws it as a link, keeping the trigger callbacks.
            #[must_use]
            pub fn link(mut self) -> Self {
                self.triggers.set(crate::schemas::Link::new());
                self
            }

            /// Draws only its icon, keeping the label as its accessible name and the trigger
            /// callbacks.
            #[must_use]
            pub fn icon_button(mut self) -> Self {
                self.triggers.set(crate::schemas::IconButton::new());
                self
            }

            /// Draws it as a badge, keeping the trigger callbacks.
            #[must_use]
            pub fn badge(mut self) -> Self {
                self.triggers.set(crate::schemas::Badge::new());
                self
            }
        }
    };
}
use trigger_methods;
