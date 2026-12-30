import {
    useCallback,
    useContext,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type { UploadChunkSize, UploadFile } from '../core/contract'
import { resolveUpload, UploadError, UploadTransfer } from '../core/upload'
import { MethodsUrlContext } from './call-method'
import { FormContext } from './form'
import { OperationScopeContext } from './operation-scope'
import { MethodTransportContext } from './surface-context'

export function useUploadTarget(component: string, uploadTarget?: string) {
    const pageUrl = useContext(MethodsUrlContext)
    // A modal draft has its own schema. Never address a page field with its local key.
    const methodsUrl =
        useContext(MethodTransportContext) && !uploadTarget ? null : pageUrl
    const context = useContext(FormContext)
    const form = uploadTarget ? undefined : context?.componentKey
    const currentValues = context?.currentValues
    // A reload can give an old item key to a different row. Live reorders keep their owners.
    const { lifetime } = useContext(OperationScopeContext)
    const revision = lifetime && `${context?.resetVersion}:${lifetime}`
    return useMemo(
        () => ({
            methodsUrl,
            component: uploadTarget ?? component,
            form,
            revision,
            state: uploadTarget
                ? () => undefined
                : (currentValues ?? (() => ({}))),
        }),
        [methodsUrl, component, uploadTarget, form, revision, currentValues],
    )
}

type UploadState =
    | { status: 'idle' | 'cancelled' | 'uploaded' }
    | { status: 'uploading'; controller: UploadTransfer }
    | {
          status: 'failed'
          error: UploadError
          file: File
          controller: UploadTransfer
      }

/**
 * Manages one upload at a time. Starting another replaces the pending one.
 * The current `onUploaded` applies the reference before the form can submit.
 */
export function useUpload({
    componentKey,
    direct = false,
    chunkSize,
    disabled = false,
    onUploaded,
}: {
    /** Absolute key of the schema component that owns this upload. */
    componentKey: string
    /** Send bytes to the signed storage URL issued by the component. */
    direct?: boolean
    /** Match the component's S3 multipart part size in kilobytes when `direct` is enabled. */
    chunkSize?: UploadChunkSize | null
    disabled?: boolean
    onUploaded: (file: UploadFile) => void
}) {
    const form = useContext(FormContext)
    const target = useUploadTarget(componentKey)
    const resolve = useCallback(
        (reference: string, signal: AbortSignal) =>
            resolveUpload(target, reference, signal),
        [target],
    )
    const [state, setState] = useState<UploadState>({ status: 'idle' })
    const [progress, setProgress] = useState(0)
    const current = useRef(state)
    // Editors can retain a callback while preparing a file asynchronously.
    const owner = useMemo(
        () => ({ target, direct, chunkSize, disabled }),
        [target, direct, chunkSize, disabled],
    )
    const mounted = useRef<typeof owner | null>(null)
    const complete = useRef(onUploaded)

    // Invalidate retained controls before React renders the next transfer.
    function show(next: UploadState) {
        current.current = next
        setState(next)
    }

    function abort() {
        if ('controller' in current.current) current.current.controller.abort()
    }

    useLayoutEffect(() => {
        complete.current = onUploaded
    })

    useLayoutEffect(() => {
        mounted.current = owner
        show({ status: 'idle' })
        return () => {
            mounted.current = null
            abort()
        }
    }, [owner])

    const cancel = () => {
        if (
            mounted.current !== owner ||
            !('controller' in state) ||
            current.current !== state
        )
            return
        state.controller.abort()
        show({ status: 'cancelled' })
    }

    const upload = async (file: File, resume?: UploadTransfer) => {
        if (disabled || target.methodsUrl === null || mounted.current !== owner)
            return
        const finish = form?.beginUpload()
        if (form && !finish) return

        if (!resume) abort()
        const controller =
            resume ?? new UploadTransfer(target, direct, chunkSize)
        const pending: UploadState = { status: 'uploading', controller }
        show(pending)
        setProgress(0)

        try {
            const result = await controller.upload(file, (percentage) => {
                if (!controller.signal.aborted) setProgress(percentage)
            })
            if (controller.signal.aborted) return

            show({ status: 'uploaded' })
            complete.current(result)
        } catch (error) {
            if (controller.signal.aborted) return
            if (current.current !== pending) throw error

            show({
                status: 'failed',
                error:
                    error instanceof UploadError ? error : new UploadError(0),
                file,
                controller,
            })
        } finally {
            finish?.()
        }
    }

    const retry = async () => {
        if (state.status !== 'failed' || current.current !== state) return
        await upload(state.file, state.controller)
    }

    return {
        status: state.status,
        progress: state.status === 'uploading' ? progress : null,
        error: state.status === 'failed' ? state.error : null,
        disabled: disabled || target.methodsUrl === null || !!form?.submitting,
        resolve,
        upload: (file: File) => upload(file),
        cancel,
        retry: state.status === 'failed' ? retry : undefined,
    }
}
