import { Radio, RadioGroup, RadioIndicator } from '@ui-sdk/react/radio'
import {
    useContext,
    useEffect,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import { flushSync } from 'react-dom'

import type {
    MethodResponse,
    MultiFactorAuthenticationProps,
    MultiFactorAuthenticationResult,
} from '../core/contract'
import { notifyOutcome } from './action-effects'
import { Link } from './action-trigger'
import { Badge } from './badge'
import { Button } from './button'
import { useClipboard, useFeedbackTooltip } from './clipboard'
import { useComponentMethod } from './component-methods'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FieldWrapper } from './field-wrapper'
import { failureMessage } from './form-updates'
import { Icon } from './icon'
import { MethodError } from './method-error'
import { Modal } from './modal'
import { redirectWithNotifications } from './notification-queue'
import { TextInput } from './text-input'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

type Provider = MultiFactorAuthenticationProps['providers'][number]['id']
type Proof = Provider | 'recovery'
type ManagementOperation = 'begin' | 'disable' | 'regenerate'

// Remounting the same page snapshot must not invalidate an email code already in transit.
const requestedChallenges = new WeakSet<
    MultiFactorAuthenticationProps['providers']
>()

function finish(redirectUrl?: string) {
    const destination = redirectUrl && URL.parse(redirectUrl, location.href)
    if (
        destination &&
        destination.origin === location.origin &&
        destination.protocol === location.protocol
    ) {
        void redirectWithNotifications(destination.href)
    } else {
        void redirectWithNotifications(location.href.split('#')[0])
    }
}

function RecoveryCodes({
    codes,
    onFinish,
}: {
    codes: string[]
    onFinish: () => void
}) {
    const t = useTranslations()
    const { copy, feedback } = useClipboard()
    const [open, setOpen] = useFeedbackTooltip(feedback)
    const text = codes.join('\n')
    const introduction = useRef<HTMLParagraphElement>(null)
    useLayoutEffect(() => introduction.current?.focus(), [])

    const download = () => {
        const link = document.createElement('a')
        link.download = 'recovery-codes.txt'
        link.href = URL.createObjectURL(
            new Blob([text], { type: 'text/plain' }),
        )
        link.click()
        setTimeout(() => URL.revokeObjectURL(link.href), 0)
    }

    return (
        <>
            <div
                className="fi-multi-factor-authentication-codes"
                data-agent-hidden=""
            >
                <p ref={introduction} tabIndex={-1}>
                    {t(
                        'filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.show_new_recovery_codes.modal.description',
                    )}
                </p>
                <ul dir="ltr">
                    {codes.map((code) => (
                        <li key={code}>
                            <code>{code}</code>
                        </li>
                    ))}
                </ul>
                <div className="fi-multi-factor-authentication-actions">
                    {withTooltip(
                        <Button color="gray" onClick={() => copy(text)}>
                            {t(
                                'filament-panels::auth/multi-factor/recovery-codes-modal-content.actions.copy.label',
                            )}
                        </Button>,
                        feedback,
                        {
                            type: 'description',
                            closeOnPress: false,
                            open: !!feedback && open,
                            onOpenChange: setOpen,
                        },
                    )}
                    <span role="status" className="fi-clipboard-feedback">
                        {feedback}
                    </span>
                    <Button color="gray" onClick={download}>
                        {t(
                            'filament-panels::auth/multi-factor/recovery-codes-modal-content.actions.download.label',
                        )}
                    </Button>
                </div>
            </div>
            <div className="fi-modal-footer">
                <Button onClick={onFinish}>
                    {t(
                        'filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.actions.continue.label',
                    )}
                </Button>
            </div>
        </>
    )
}

interface VerificationProps {
    component: string
    proofs: Proof[]
    revealablePasswords: boolean
}

interface VerificationFormProps extends VerificationProps {
    operation: ManagementOperation | 'confirm' | 'challenge'
    challengeProviders?: MultiFactorAuthenticationProps['providers']
    provider?: Provider
    setup?: MultiFactorAuthenticationResult
    submitLabel: string
    onCancel?: () => void
    onSuccess: (result: MultiFactorAuthenticationResult) => void
}

function VerificationForm({
    component,
    operation,
    challengeProviders,
    provider,
    proofs,
    revealablePasswords,
    setup,
    submitLabel,
    onCancel,
    onSuccess,
}: VerificationFormProps) {
    const t = useTranslations()
    const { write } = useComponentMethod(component)
    const notifications = useContext(ErrorNotificationsContext)
    const [proof, setProof] = useState<Proof | undefined>(proofs[0])
    const [value, setValue] = useState('')
    const [error, setError] = useState<string | string[]>()
    const [requested, setRequested] = useState(
        () =>
            operation === 'confirm' ||
            (!!challengeProviders &&
                requestedChallenges.has(challengeProviders)),
    )
    const [pending, setPending] = useState<'send' | 'submit'>()
    const request = useRef<AbortController | null>(null)
    const id = useId()
    const providers = proofs.filter((choice) => choice !== 'recovery')

    const selectProof = (next: Proof) => {
        setProof(next)
        setValue('')
        setError(undefined)
    }

    useLayoutEffect(() => () => request.current?.abort(), [])
    useLayoutEffect(() => {
        if (error || operation === 'confirm')
            document.getElementById(id)?.focus()
    }, [error, id, operation])

    const send = async (kind: 'send' | 'submit') => {
        if (request.current) return
        const controller = new AbortController()
        request.current = controller
        const { signal } = controller
        setPending(kind)
        setError(undefined)

        let methodArguments
        if (kind === 'send') {
            if (challengeProviders) requestedChallenges.add(challengeProviders)
            setRequested(true)
            methodArguments = {
                operation: requested ? 'resend' : 'send',
                provider: 'email',
            }
        } else if (operation === 'challenge' || operation === 'confirm') {
            methodArguments = { operation, provider: proof, code: value }
        } else {
            methodArguments = proof
                ? { operation, provider, proof, code: value }
                : { operation, provider, password: value }
        }

        try {
            const response: MethodResponse = await write(
                'authenticate',
                methodArguments,
                { signal },
            ).catch((error) => {
                if (error instanceof MethodError && error.errors)
                    return { result: null, errors: error.errors }
                throw error
            })
            if (signal.aborted) return
            if (response.errors && Object.keys(response.errors).length) {
                setError(
                    response.errors[proof ? 'code' : 'password'] ??
                        Object.values(response.errors)[0],
                )
                return
            }
            if (response.outcome) {
                notifyOutcome(response, undefined, t)
                return
            }
            if (!response.result || typeof response.result !== 'object')
                throw new MethodError(
                    t('filament-forms::form.errors.connection'),
                    0,
                )
            setValue('')
            if (kind === 'send') {
                if (requested || operation !== 'challenge')
                    document.getElementById(id)?.focus()
            } else {
                onSuccess(response.result as MultiFactorAuthenticationResult)
            }
        } catch (error) {
            if (signal.aborted) return
            const status =
                error instanceof MethodError ? error.status : undefined
            notifyRequestFailure(notifications, status, {
                title:
                    status === 429
                        ? t(
                              'filament-panels::auth/multi-factor/app/actions/set-up.modal.form.code.messages.rate_limited',
                          )
                        : failureMessage(error, t),
            })
        } finally {
            if (!signal.aborted) {
                request.current = null
                setPending(undefined)
            }
        }
    }

    useEffect(() => {
        if (!challengeProviders || proof !== 'email' || requested) return

        // Let Strict Mode clean up its first effect before dispatching a write.
        let active = true
        queueMicrotask(() => {
            if (active && !requestedChallenges.has(challengeProviders))
                void send('send')
        })
        return () => {
            active = false
        }
    }, [challengeProviders, proof, requested])

    const field = {
        id,
        value,
        onValueChange: (value: string) => {
            setValue(value)
            setError(undefined)
        },
        readOnly: !!pending,
        required: true,
        error,
        autocapitalize: 'none',
        extraInputAttributes: {
            'data-agent-secret': '',
            spellcheck: 'false',
            ...(proof && { dir: 'ltr' }),
        },
    }
    const sendCode = proof === 'email' && (
        <Link disabled={!!pending} onClick={() => send('send')}>
            {requested
                ? t(
                      'filament-panels::auth/multi-factor/email/provider.login_form.code.actions.resend.label',
                  )
                : t(
                      'filament-panels::auth/multi-factor/email/provider.login_form.label',
                  )}
        </Link>
    )
    const switchCode = proof !== 'email' && proofs.includes('recovery') && (
        <Link
            disabled={!!pending}
            onClick={() => {
                flushSync(() =>
                    selectProof(proof === 'app' ? 'recovery' : 'app'),
                )
                document.getElementById(id)?.focus()
            }}
        >
            {proof === 'app'
                ? t(
                      'filament-panels::auth/multi-factor/app/provider.login_form.code.actions.use_recovery_code.label',
                  )
                : t(
                      'filament-panels::auth/multi-factor/app/provider.login_form.label',
                  )}
        </Link>
    )
    const submit = (
        <Button
            type="submit"
            color={
                operation === 'disable' || operation === 'regenerate'
                    ? 'danger'
                    : 'primary'
            }
            aria-busy={pending === 'submit' || undefined}
            disabled={!!pending}
            focusableWhenDisabled
        >
            {submitLabel}
        </Button>
    )

    return (
        <form
            className="fi-multi-factor-authentication-form"
            method="post"
            autoComplete="off"
            onSubmit={(event) => {
                event.preventDefault()
                event.stopPropagation()
                void send('submit')
            }}
        >
            {setup && provider === 'app' && (
                <div
                    className="fi-multi-factor-authentication-pairing"
                    data-agent-hidden=""
                >
                    {setup.qrCode?.startsWith('data:image/') && (
                        <>
                            <p>
                                {t(
                                    'filament-panels::auth/multi-factor/app/actions/set-up.modal.content.qr_code.instruction',
                                )}
                            </p>
                            <img
                                src={setup.qrCode}
                                alt={t(
                                    'filament-panels::auth/multi-factor/app/actions/set-up.modal.content.qr_code.alt',
                                )}
                            />
                        </>
                    )}
                    <TextInput
                        name="secret"
                        label={t(
                            'filament-panels::auth/multi-factor/app/actions/set-up.modal.content.text_code.label',
                        )}
                        readOnly
                        copyable
                        value={setup.secret}
                        autocomplete="off"
                        extraInputAttributes={{ dir: 'ltr', form: '' }}
                    />
                </div>
            )}
            {providers.length > 1 && (
                <FieldWrapper
                    field={{}}
                    label={t(
                        'filament-panels::auth/pages/login.multi_factor.form.provider.label',
                    )}
                >
                    <RadioGroup
                        className="fi-fo-radio"
                        value={proof === 'recovery' ? 'app' : proof}
                        disabled={pending === 'submit'}
                        readOnly={pending === 'send'}
                        onValueChange={(next) => {
                            if (next) selectProof(next as Provider)
                        }}
                    >
                        {providers.map((choice) => (
                            <label key={choice} className="fi-fo-radio-label">
                                <Radio
                                    className="fi-radio-input"
                                    value={choice}
                                >
                                    <RadioIndicator />
                                </Radio>
                                {t(
                                    `filament-panels::auth/multi-factor/${choice}/provider.management_schema.actions.label`,
                                )}
                            </label>
                        ))}
                    </RadioGroup>
                </FieldWrapper>
            )}
            {proof === 'app' || proof === 'email' ? (
                <TextInput
                    {...field}
                    key={proof}
                    name="code"
                    label={t(
                        `filament-panels::auth/multi-factor/${proof}/provider.login_form.code.label`,
                    )}
                    autocomplete="one-time-code"
                    inputMode={proof === 'app' ? 'numeric' : undefined}
                    wrapper={{
                        slots: {
                            aboveContent: sendCode,
                            belowContent: switchCode,
                        },
                    }}
                />
            ) : (
                <TextInput
                    {...field}
                    name={proof ? 'code' : 'password'}
                    label={
                        proof
                            ? t(
                                  'filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.label',
                              )
                            : t(
                                  'filament-panels::auth/multi-factor/app/actions/set-up.modal.form.password.label',
                              )
                    }
                    type="password"
                    revealable={revealablePasswords}
                    autocomplete={proof ? 'one-time-code' : 'current-password'}
                    wrapper={{ slots: { belowContent: switchCode } }}
                />
            )}
            {onCancel ? (
                <div className="fi-modal-footer">
                    <Button color="gray" onClick={onCancel}>
                        {t('filament-actions::modal.actions.cancel.label')}
                    </Button>
                    {submit}
                </div>
            ) : (
                submit
            )}
        </form>
    )
}

interface ManagementActionProps extends VerificationProps {
    operation: ManagementOperation
    provider: Provider
}

function ManagementAction({
    component,
    operation,
    provider,
    proofs,
    revealablePasswords,
}: ManagementActionProps) {
    const t = useTranslations()
    const [open, setOpen] = useState(false)
    const [result, setResult] = useState<MultiFactorAuthenticationResult>()
    const codes = result?.recoveryCodes
    const disabling = operation === 'disable'
    const actionKey = `filament-panels::auth/multi-factor/${provider}/actions/${disabling ? 'disable' : 'set-up'}`
    const action =
        operation === 'regenerate'
            ? t(
                  'filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.label',
              )
            : t(`${actionKey}.modal.heading`)
    const trigger =
        operation === 'regenerate' ? (
            <Link>{action}</Link>
        ) : (
            <Button
                color={disabling ? 'danger' : 'primary'}
                variant={disabling ? 'outlined' : 'solid'}
                aria-label={disabling ? t(`${actionKey}.aria_label`) : action}
            >
                <Icon
                    alias={`panels::auth.multi-factor.${provider}.actions.${disabling ? 'disable' : 'set-up'}`}
                    size="sm"
                />
                {t(`${actionKey}.label`)}
            </Button>
        )

    const close = () => {
        setOpen(false)
        setResult(undefined)
    }

    const complete = (response: MultiFactorAuthenticationResult) => {
        if (response.recoveryCodes || (operation === 'begin' && !result)) {
            setResult(response)
            return
        }
        close()
        finish(response.redirectUrl)
    }

    return (
        <Modal
            trigger={trigger}
            open={open}
            onOpenChange={(next) => (next ? setOpen(true) : close())}
            closeByEscaping={!codes}
            closeByClickingAway={false}
            closeButton={!codes}
            autofocus
            heading={
                codes
                    ? t(
                          'filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.show_new_recovery_codes.modal.heading',
                      )
                    : action
            }
            description={
                disabling
                    ? t(`${actionKey}.modal.description`)
                    : !codes && operation === 'regenerate'
                      ? t(
                            'filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.modal.description',
                        )
                      : null
            }
        >
            {open &&
                (codes ? (
                    <RecoveryCodes
                        codes={codes}
                        onFinish={() => {
                            close()
                            finish(result.redirectUrl)
                        }}
                    />
                ) : (
                    <VerificationForm
                        key={result ? 'confirm' : operation}
                        component={component}
                        provider={provider}
                        proofs={result ? [provider] : proofs}
                        revealablePasswords={revealablePasswords}
                        operation={result ? 'confirm' : operation}
                        setup={result}
                        submitLabel={
                            result
                                ? t(
                                      `filament-panels::auth/multi-factor/${provider}/actions/set-up.modal.actions.submit.label`,
                                  )
                                : operation === 'begin'
                                  ? t(
                                        'filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.actions.continue.label',
                                    )
                                  : action
                        }
                        onCancel={close}
                        onSuccess={complete}
                    />
                ))}
        </Modal>
    )
}

export function MultiFactorAuthentication({
    component,
    mode,
    providers: methods,
    recoverable,
    regenerableRecoveryCodes,
    revealablePasswords,
}: MultiFactorAuthenticationProps & { component: string }) {
    const t = useTranslations()
    const [session, setSession] = useState(0)
    useLayoutEffect(() => {
        // Clear credentials and abort pending requests before the browser caches the document.
        const clear = () =>
            flushSync(() => setSession((current) => current + 1))
        window.addEventListener('pagehide', clear)
        return () => window.removeEventListener('pagehide', clear)
    }, [])

    const enabled = methods.filter(({ enabled }) => enabled)
    const proofs: Proof[] = enabled.map(({ id }) => id)
    if (recoverable && proofs.includes('app')) proofs.push('recovery')
    const key = `${session}:${component}:${mode}:${proofs.join()}`

    if (mode === 'challenge') {
        if (!proofs.length) return null

        return (
            <div className="fi-multi-factor-authentication" key={key}>
                <VerificationForm
                    component={component}
                    operation="challenge"
                    challengeProviders={methods}
                    proofs={proofs}
                    revealablePasswords={revealablePasswords}
                    submitLabel={t(
                        'filament-panels::auth/pages/login.multi_factor.form.actions.authenticate.label',
                    )}
                    onSuccess={({ redirectUrl }) => finish(redirectUrl)}
                />
            </div>
        )
    }

    const disabled = methods.filter(({ enabled }) => !enabled)
    const shown = mode === 'setup' ? disabled : [...enabled, ...disabled]

    return (
        <div className="fi-multi-factor-authentication" key={key}>
            {shown.map(({ id, enabled, canDisable = true }) => {
                const management = `filament-panels::auth/multi-factor/${id}/provider.management_schema.actions`
                const properties = {
                    component,
                    provider: id,
                    proofs,
                    revealablePasswords,
                }

                return (
                    <div
                        key={id}
                        className="fi-multi-factor-authentication-method"
                    >
                        <div className="fi-multi-factor-authentication-label">
                            {t(`${management}.label`)}
                            <Badge color={enabled ? 'success' : 'gray'}>
                                {t(
                                    `${management}.messages.${enabled ? 'enabled' : 'disabled'}`,
                                )}
                            </Badge>
                        </div>
                        <p>{t(`${management}.below_content`)}</p>
                        {(!enabled || canDisable) && (
                            <ManagementAction
                                {...properties}
                                operation={enabled ? 'disable' : 'begin'}
                            />
                        )}
                        {enabled &&
                            id === 'app' &&
                            recoverable &&
                            regenerableRecoveryCodes && (
                                <div className="fi-multi-factor-authentication-actions">
                                    <ManagementAction
                                        {...properties}
                                        operation="regenerate"
                                    />
                                </div>
                            )}
                    </div>
                )
            })}
        </div>
    )
}
