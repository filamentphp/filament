import {
    Button,
    Confirmation,
    Modal,
    Notifications,
} from '@filament-hq/ui/react'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

function Workspace() {
    const [editing, setEditing] = useState(false)
    const [publishing, setPublishing] = useState(false)
    const [status, setStatus] = useState('Draft')

    return (
        <main style={{ paddingBlock: '100vh' }}>
            <h1>Workspace</h1>
            <p role="status">{status}</p>
            <Modal
                heading="Workspace settings"
                description="Manage this workspace and its projects."
                trigger={<Button>Settings</Button>}
                open={editing}
                onOpenChange={setEditing}
            >
                <Confirmation
                    heading="Archive workspace?"
                    description="Projects will become read-only."
                    trigger={<Button>Archive</Button>}
                    cancelLabel="Cancel"
                    confirmLabel="Archive workspace"
                    action={async () => {
                        throw new Error(
                            'Move active projects before archiving.',
                        )
                    }}
                />
                <Button color="gray" onClick={() => setEditing(false)}>
                    Done
                </Button>
            </Modal>
            <Modal heading="Activity log" trigger={<Button>Activity</Button>}>
                {Array.from({ length: 60 }, (_, index) => (
                    <p key={index}>Published revision {index + 1}</p>
                ))}
            </Modal>
            <Modal
                heading="Project history"
                eyebrow="Workspace"
                icon="heroicon-document-duplicate"
                alignment="center"
                width="sm"
                slideOver
                slideOverPosition="start"
                stickyHeader
                stickyFooter
                closeButton
                closeByClickingAway={false}
                closeByEscaping={false}
                autofocus
                trigger={<Button>History</Button>}
            >
                <div>
                    <input aria-label="Search revisions" />
                    {Array.from({ length: 40 }, (_, index) => (
                        <p key={index}>Revision {index + 1}</p>
                    ))}
                </div>
                <div className="fi-modal-footer">
                    <Modal
                        alert
                        heading="Restore revision?"
                        trigger={<Button>Restore</Button>}
                        closeByClickingAway
                        closeButton={false}
                        autofocus={false}
                    >
                        <input aria-label="Reason" />
                    </Modal>
                </div>
            </Modal>
            <Confirmation
                open={publishing}
                onOpenChange={setPublishing}
                heading="Publish workspace?"
                description="Everyone on your team will see revision 259b52cee86a448a81341ff389de52fc58cd94c9."
                trigger={<Button>Publish</Button>}
                cancelLabel="Keep editing this draft"
                confirmLabel="Publish this revision and notify all workspace members"
                action={async () => setStatus('Published')}
            />
        </main>
    )
}

createRoot(document.getElementById('root')!).render(
    <Notifications>
        <Workspace />
    </Notifications>,
)
