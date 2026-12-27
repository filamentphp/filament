import type { MethodResponse } from '../core/contract'
import type { useComponentMethod } from './component-methods'
import type { FormWriteOptions } from './form'
import { unconfirmed, unknownOutcome } from './method-error'

// Keep the submission blocked without presenting confirmed completion as an error.
export const recovered = Symbol('recovered')

export function actionRequestId() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('')
}

export async function writeAction(
    methods: ReturnType<typeof useComponentMethod>,
    method: string,
    args: Record<string, unknown>,
    options: FormWriteOptions & { signal: AbortSignal; retryable?: true },
): Promise<MethodResponse> {
    if (!options.retryable) return methods.write(method, args, options)

    const { signal } = options
    const modal = method === 'applySurface'
    const requestId = actionRequestId()
    const input = modal
        ? { ...args, mount: { ...(args.mount as object), requestId } }
        : { ...args, requestId }
    let response: MethodResponse
    try {
        response = await methods.write(method, input, options)
    } catch (error) {
        if (signal.aborted || !unconfirmed(error)) throw error
        response = modal ? { result: unknownOutcome } : unknownOutcome
    }

    const feedback = (
        modal ? response.result : response
    ) as MethodResponse | null
    if (feedback?.outcome !== 'unknown' || signal.aborted) return response

    // A receipt confirms the write, but cannot restore a lost draft or redirect.
    const receipt = await methods
        .call<{ id: string; outcome: string }>(
            'actionResult',
            { requestId },
            signal,
        )
        .catch(() => null)
    if (signal.aborted || receipt?.id !== requestId) return response

    let message: string
    switch (receipt.outcome) {
        case 'accepted': {
            const accepted = {result: null, outcome: 'accepted', requestId} as const
            return modal ? { ...response, result: accepted } : accepted
        }
        case 'success':
            message =
                'The action completed. Reload the page to see the changes.'
            break
        case 'partialSuccess':
            message =
                'The action completed in part. Check the result before continuing.'
            break
        case 'failure':
        case 'halt':
        case 'cancel':
            message =
                'The action did not complete. Reload the page before trying again.'
            break
        default:
            return response
    }
    const update = { message, [recovered]: receipt.outcome === 'success' }
    return modal
        ? { ...response, result: { ...feedback, ...update } }
        : { ...response, ...update }
}
