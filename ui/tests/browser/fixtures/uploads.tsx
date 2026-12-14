import {
    registerComponents,
    Schema,
    UploadError,
    useField,
    useUpload,
} from '@filament-hq/ui/react'
import { StrictMode, useEffect, useState } from 'react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

const url = '/admin/edit?project=7'
let prepared: () => Promise<void>

function Editor() {
    const [finished, setFinished] = useState(0)
    return (
        <button
            type="button"
            onClick={async () => {
                await prepared()
                setFinished(finished + 1)
            }}
        >
            Finish paste ({finished})
        </button>
    )
}

interface AttachmentProps {
    name: string
    componentKey: string
}

function Attachment(props: AttachmentProps) {
    const [endpoint, setEndpoint] = useState(url)
    return (
        <fieldset>
            <legend>{props.name}</legend>
            <input
                aria-label="Upload URL"
                value={endpoint}
                onChange={(event) => setEndpoint(event.target.value)}
            />
            <MethodsUrlContext.Provider value={endpoint}>
                <AttachmentControl {...props} />
            </MethodsUrlContext.Provider>
        </fieldset>
    )
}

function AttachmentControl({ name, componentKey }: AttachmentProps) {
    const field = useField({ name, live: null })
    const reference = typeof field.value === 'string' ? field.value : ''
    const [disabled, setDisabled] = useState(false)
    const [direct, setDirect] = useState(false)
    const [chunked, setChunked] = useState(false)
    const transfer = useUpload({
        componentKey,
        direct,
        chunkBytes: chunked ? 5 * 1024 * 1024 : null,
        disabled,
        onUploaded: (file) => field.commit(file.reference),
    })
    const [retained, setRetained] = useState<typeof transfer>()
    const [lookup, setLookup] = useState<string>()
    const [preview, setPreview] = useState('')
    const { resolve } = transfer

    useEffect(() => {
        if (!lookup) return
        const controller = new AbortController()
        setPreview('')
        void resolve(lookup, controller.signal).then(
            (file) => setPreview(file.previewUrl ?? ''),
            (error) => {
                if (error instanceof UploadError)
                    setPreview(String(error.status))
            },
        )
        return () => controller.abort()
    }, [resolve, lookup])

    return (
        <>
            <button
                type="button"
                onClick={() => {
                    prepared = () =>
                        transfer.upload(new File(['paste'], 'paste.txt'))
                }}
            >
                Prepare paste
            </button>
            <button
                type="button"
                disabled={transfer.disabled}
                onClick={() => {
                    // Exceed loopback socket buffers without copying the file through Playwright.
                    const file = new File(
                        [new Uint8Array((chunked ? 16 : 32) * 1024 * 1024)],
                        'scan.bin',
                    )
                    void transfer.upload(file)
                }}
            >
                Paste large file
            </button>
            <button type="button" onClick={() => setDisabled(!disabled)}>
                Toggle editing
            </button>
            <label>
                <input
                    type="checkbox"
                    checked={direct}
                    onChange={() => setDirect(!direct)}
                />
                Direct upload
            </label>
            <label>
                <input
                    type="checkbox"
                    checked={chunked}
                    onChange={() => setChunked(!chunked)}
                />
                Chunked upload
            </label>
            <input
                type="file"
                aria-label="Attachment"
                disabled={transfer.disabled}
                onChange={(event) => {
                    const file = event.target.files?.[0]
                    if (file) void transfer.upload(file)
                    event.target.value = ''
                }}
            />
            <output aria-label="Reference">{reference}</output>
            <output aria-label="Transfer">
                {transfer.status} {transfer.error?.status}
                {transfer.error?.retryAfter &&
                    ` retry in ${transfer.error.retryAfter}`}
            </output>
            {transfer.progress !== null && (
                <>
                    <progress
                        aria-label="Sent"
                        max={100}
                        value={transfer.progress}
                    />
                    <button type="button" onClick={transfer.cancel}>
                        Cancel
                    </button>
                </>
            )}
            {transfer.retry && (
                <>
                    <button type="button" onClick={transfer.retry}>
                        Retry
                    </button>
                    <button type="button" onClick={transfer.cancel}>
                        Dismiss
                    </button>
                </>
            )}
            <button type="button" onClick={() => setRetained(transfer)}>
                Retain controls
            </button>
            {retained && (
                <button
                    type="button"
                    onClick={retained.retry ?? retained.cancel}
                >
                    Retained {retained.retry ? 'retry' : 'cancel'}
                </button>
            )}
            <button type="button" onClick={() => setLookup(reference)}>
                Preview
            </button>
            <output aria-label="Preview result">
                {lookup === reference && preview}
            </output>
        </>
    )
}

registerComponents({
    attachment: (props: { name: string }, _children, _schema, key) => (
        <Attachment {...props} componentKey={key} />
    ),
})

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <MethodsUrlContext.Provider value="/admin/edit?project=7">
            <main>
                <h1>Project documents</h1>
                <Editor />
                <Schema
                    schema={[
                        {
                            type: 'form',
                            key: 'project',
                            props: {
                                state: {
                                    title: 'Draft',
                                    receipt: 'original',
                                    invoice: null,
                                },
                                submitActionLabel: 'Save',
                            },
                            schema: [
                                {
                                    type: 'text-input',
                                    key: 'project.title',
                                    props: {
                                        name: 'title',
                                        label: 'Title',
                                        type: 'text',
                                        live: null,
                                    },
                                },
                                {
                                    type: 'attachment',
                                    key: 'project.receipt',
                                    props: { name: 'receipt' },
                                },
                                {
                                    type: 'attachment',
                                    key: 'project.invoice',
                                    props: { name: 'invoice' },
                                    hiddenWhen: {
                                        eq: [
                                            { state: 'title' },
                                            { value: 'Private' },
                                        ],
                                    },
                                },
                            ],
                        },
                    ]}
                />
            </main>
        </MethodsUrlContext.Provider>
    </StrictMode>,
)
